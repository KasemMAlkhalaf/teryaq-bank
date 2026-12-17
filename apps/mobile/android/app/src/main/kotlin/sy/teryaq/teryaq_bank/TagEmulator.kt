package sy.teryaq.teryaq_bank

/**
 * Answers a phone that touches this one as a read-only NFC Forum Type 4 tag
 * holding one web address. Plain Kotlin (no Android classes), so the whole
 * conversation is covered by TagEmulatorTest.
 *
 * Only the address of a payment request is sent: no account, token or PIN.
 */
class TagEmulator(url: String) {
    private val ndefFile: ByteArray
    private val capability: ByteArray
    private var selected: ByteArray? = null

    init {
        val message = uriMessage(url)
        ndefFile = byteArrayOf((message.size shr 8).toByte(), message.size.toByte()) + message
        capability = byteArrayOf(
            0x00, 0x0F, // this file is 15 bytes
            0x20, // mapping version 2.0
            0x00, 0x7F, // at most 127 bytes a read
            0x00, 0x34, // at most 52 bytes a write (there are none)
            0x04, 0x06, 0xE1.toByte(), 0x04, // the NDEF file is E104
            (ndefFile.size shr 8).toByte(), ndefFile.size.toByte(),
            0x00, 0xFF.toByte(), // anyone reads, nobody writes
        )
    }

    fun answer(apdu: ByteArray): ByteArray {
        if (apdu.size < 4) return WRONG_LENGTH
        val ins = apdu[1].toInt() and 0xFF
        val p1 = apdu[2].toInt() and 0xFF
        val p2 = apdu[3].toInt() and 0xFF
        if (apdu[0].toInt() != 0) return NOT_SUPPORTED
        return when (ins) {
            0xA4 -> select(p1, apdu)
            0xB0 -> read((p1 shl 8) or p2, if (apdu.size > 4) apdu[4].toInt() and 0xFF else 0)
            else -> NOT_SUPPORTED // UPDATE BINARY included: the tag is read-only
        }
    }

    private fun select(p1: Int, apdu: ByteArray): ByteArray {
        val length = if (apdu.size > 4) apdu[4].toInt() and 0xFF else 0
        if (apdu.size < 5 + length) return WRONG_LENGTH
        val name = apdu.copyOfRange(5, 5 + length)
        return when {
            p1 == 0x04 && name.contentEquals(AID) -> OK.also { selected = null }
            p1 == 0x00 && name.contentEquals(CAPABILITY_ID) -> OK.also { selected = capability }
            p1 == 0x00 && name.contentEquals(NDEF_ID) -> OK.also { selected = ndefFile }
            else -> NOT_FOUND
        }
    }

    private fun read(offset: Int, le: Int): ByteArray {
        val file = selected ?: return NOT_ALLOWED
        if (offset >= file.size) return WRONG_OFFSET
        val length = if (le == 0) 256 else le
        return file.copyOfRange(offset, minOf(file.size, offset + length)) + OK
    }

    companion object {
        val AID = byteArrayOf(0xD2.toByte(), 0x76, 0x00, 0x00, 0x85.toByte(), 0x01, 0x01)
        private val CAPABILITY_ID = byteArrayOf(0xE1.toByte(), 0x03)
        private val NDEF_ID = byteArrayOf(0xE1.toByte(), 0x04)
        private val OK = byteArrayOf(0x90.toByte(), 0x00)
        val NOT_FOUND = byteArrayOf(0x6A, 0x82.toByte())
        private val NOT_ALLOWED = byteArrayOf(0x69, 0x86.toByte())
        private val NOT_SUPPORTED = byteArrayOf(0x6D, 0x00)
        private val WRONG_LENGTH = byteArrayOf(0x67, 0x00)
        private val WRONG_OFFSET = byteArrayOf(0x6B, 0x00)

        /** One short "well-known URI" record; 0x04 stands for https://. */
        fun uriMessage(url: String): ByteArray {
            require(url.startsWith("https://")) { "https only" }
            val rest = url.removePrefix("https://").toByteArray(Charsets.UTF_8)
            require(rest.size < 250) { "too long" }
            return byteArrayOf(0xD1.toByte(), 0x01, (rest.size + 1).toByte(), 0x55, 0x04) + rest
        }
    }
}
