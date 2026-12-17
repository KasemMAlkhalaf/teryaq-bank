package sy.teryaq.teryaq_bank

import android.nfc.cardemulation.HostApduService
import android.os.Bundle

/**
 * "Receive by touch": while the owner's receive screen is open (and only
 * then), this phone looks like an NFC tag with the payment request's link.
 */
class TapService : HostApduService() {
    override fun processCommandApdu(apdu: ByteArray?, extras: Bundle?): ByteArray =
        emulator?.answer(apdu ?: ByteArray(0)) ?: TagEmulator.NOT_FOUND

    override fun onDeactivated(reason: Int) {}

    companion object {
        /** Null: nothing to share, so the phone answers "no such tag". */
        @Volatile
        var emulator: TagEmulator? = null
    }
}
