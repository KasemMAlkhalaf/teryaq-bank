package sy.teryaq.teryaq_bank

import android.app.PendingIntent
import android.content.ComponentName
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.net.Uri
import android.nfc.NdefMessage
import android.nfc.NdefRecord
import android.nfc.NfcAdapter
import android.nfc.Tag
import android.nfc.cardemulation.CardEmulation
import android.nfc.tech.Ndef
import android.nfc.tech.NdefFormatable
import android.os.Build
import android.provider.Settings
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

/**
 * NFC for the app (Dart side: lib/core/nfc.dart).
 *
 * - Reading: a touched tag's link arrives as an intent, which app_links hands
 *   to Dart like any opened link.
 * - Sharing: [TapService] answers as a tag while the screen is open.
 * - Writing a shop's sticker, checked by reading it back, optionally locked.
 */
class MainActivity : FlutterActivity() {
    private val adapter: NfcAdapter? by lazy { NfcAdapter.getDefaultAdapter(this) }
    private var resumed = false
    private var shared: TagEmulator? = null
    private var write: Write? = null

    private class Write(val url: String, val lock: Boolean, val result: MethodChannel.Result)

    private val canEmulate get() = packageManager.hasSystemFeature(PackageManager.FEATURE_NFC_HOST_CARD_EMULATION)

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "teryaq/nfc").setMethodCallHandler { call, result ->
            when (call.method) {
                "state" -> result.success(mapOf("present" to (adapter != null), "enabled" to (adapter?.isEnabled == true), "share" to canEmulate))
                "settings" -> {
                    startActivity(Intent(Settings.ACTION_NFC_SETTINGS))
                    result.success(null)
                }
                "share" -> {
                    shared = TagEmulator(call.argument<String>("url")!!)
                    applyShare()
                    result.success(null)
                }
                "stopShare" -> {
                    shared = null
                    applyShare()
                    result.success(null)
                }
                "write" -> startWriting(Write(call.argument<String>("url")!!, call.argument<Boolean>("lock") == true, result))
                "stopWrite" -> {
                    finishWriting("cancelled")
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }
    }

    override fun onResume() {
        super.onResume()
        resumed = true
        listenForTags(true)
        applyShare()
        if (write != null) readerMode(true)
    }

    override fun onPause() {
        listenForTags(false)
        resumed = false
        applyShare()
        if (write != null) readerMode(false)
        super.onPause()
    }

    override fun onDestroy() {
        finishWriting("cancelled")
        super.onDestroy()
    }

    /** While the app is open, a touched tag comes here instead of a second copy of the app. */
    private fun listenForTags(on: Boolean) {
        val nfc = adapter ?: return
        if (!on) return nfc.disableForegroundDispatch(this)
        if (!nfc.isEnabled) return
        val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) PendingIntent.FLAG_MUTABLE else 0
        val intent = PendingIntent.getActivity(this, 0, Intent(this, javaClass).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP), flags)
        val links = IntentFilter(NfcAdapter.ACTION_NDEF_DISCOVERED).apply {
            addDataScheme("https")
            addDataAuthority(getString(R.string.link_host), null)
        }
        nfc.enableForegroundDispatch(this, intent, arrayOf(links), null)
    }

    /** Never shares from the background or a locked phone. */
    private fun applyShare() {
        val on = resumed && shared != null
        TapService.emulator = if (on) shared else null
        val nfc = adapter ?: return
        if (!canEmulate) return
        val cards = CardEmulation.getInstance(nfc)
        // Ahead of other wallets on this phone while the screen is open.
        if (on) cards.setPreferredService(this, ComponentName(this, TapService::class.java)) else cards.unsetPreferredService(this)
    }

    private fun startWriting(next: Write) {
        finishWriting("cancelled")
        if (adapter?.isEnabled != true) return next.result.error("off", null, null)
        write = next
        if (resumed) readerMode(true)
    }

    private fun readerMode(on: Boolean) {
        val nfc = adapter ?: return
        if (!on) {
            nfc.disableReaderMode(this)
            return
        }
        val kinds = NfcAdapter.FLAG_READER_NFC_A or NfcAdapter.FLAG_READER_NFC_B or NfcAdapter.FLAG_READER_NFC_F or NfcAdapter.FLAG_READER_NFC_V
        nfc.enableReaderMode(this, { tag -> onTagToWrite(tag) }, kinds, null)
    }

    /** On a background thread: writing is slow. A failed touch can be tried again. */
    private fun onTagToWrite(tag: Tag) {
        val job = write ?: return
        val error = try {
            writeTag(tag, job)
        } catch (_: Exception) {
            "lost"
        }
        runOnUiThread { if (write === job) finishWriting(error) }
    }

    private fun writeTag(tag: Tag, job: Write): String? {
        val message = NdefMessage(NdefRecord.createUri(Uri.parse(job.url)))
        val ndef = Ndef.get(tag)
        if (ndef == null) {
            val blank = NdefFormatable.get(tag) ?: return "unsupported"
            blank.use {
                it.connect()
                if (job.lock) it.formatReadOnly(message) else it.format(message)
            }
            return null
        }
        ndef.use {
            it.connect()
            if (!it.isWritable) return "read_only"
            if (it.maxSize < message.toByteArray().size) return "too_small"
            it.writeNdefMessage(message)
            if (it.ndefMessage != message) return "lost"
            if (job.lock && !it.makeReadOnly()) return "not_locked"
        }
        return null
    }

    private fun finishWriting(error: String?) {
        val job = write ?: return
        write = null
        if (resumed) readerMode(false)
        if (error == null) job.result.success(null) else job.result.error(error, null, null)
    }
}
