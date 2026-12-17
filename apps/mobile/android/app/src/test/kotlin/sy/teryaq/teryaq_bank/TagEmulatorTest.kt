package sy.teryaq.teryaq_bank

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Test

/** Plays the reading phone: the same steps iOS and Android take with a Type 4 tag. */
class TagEmulatorTest {
    private val url = "https://bank.kasemalkhalaf.org/t/pay/pi_abcdefghijklmnopqrstuvwx"

    private fun hex(s: String) = s.replace(" ", "").chunked(2).map { it.toInt(16).toByte() }.toByteArray()

    private fun TagEmulator.ok(apdu: String): ByteArray {
        val r = answer(hex(apdu))
        assertArrayEquals(hex("9000"), r.copyOfRange(r.size - 2, r.size))
        return r.copyOfRange(0, r.size - 2)
    }

    private fun read(tag: TagEmulator, chunk: Int): String {
        tag.ok("00A4040007D276000085010100")
        tag.ok("00A4000C02E103")
        val cc = tag.ok("00B000000F")
        assertEquals(15, cc.size)
        assertArrayEquals(hex("E104"), cc.copyOfRange(9, 11))
        tag.ok("00A4000C02E104")
        val size = tag.ok("00B0000002").let { ((it[0].toInt() and 0xFF) shl 8) or (it[1].toInt() and 0xFF) }
        assertEquals(size + 2, ((cc[11].toInt() and 0xFF) shl 8) or (cc[12].toInt() and 0xFF))
        var message = ByteArray(0)
        while (message.size < size) {
            message += tag.ok("00B0%04X%02X".format(2 + message.size, minOf(chunk, size - message.size)))
        }
        // D1 01 len 'U' 04: one short URI record starting with https://
        assertArrayEquals(hex("D101"), message.copyOfRange(0, 2))
        assertEquals(size - 4, message[2].toInt() and 0xFF)
        assertArrayEquals(hex("5504"), message.copyOfRange(3, 5))
        return "https://" + String(message, 5, message.size - 5, Charsets.UTF_8)
    }

    @Test
    fun aPhoneReadsTheLinkInAnyChunkSize() {
        for (chunk in listOf(1, 15, 59, 127, 255)) assertEquals(url, read(TagEmulator(url), chunk))
    }

    @Test
    fun itIsReadOnlyAndRefusesAnythingElse() {
        val tag = TagEmulator(url)
        assertArrayEquals(hex("6A82"), tag.answer(hex("00A4040007A0000000031010"))) // a Visa reader
        assertArrayEquals(hex("6986"), tag.answer(hex("00B0000002"))) // read before select
        tag.ok("00A4040007D276000085010100")
        tag.ok("00A4000C02E104")
        assertArrayEquals(hex("6D00"), tag.answer(hex("00D600000200FF"))) // write
        assertArrayEquals(hex("6B00"), tag.answer(hex("00B07F0010"))) // past the end
        assertArrayEquals(hex("6700"), tag.answer(ByteArray(0)))
        assertArrayEquals(hex("6700"), tag.answer(hex("00A4040007D2"))) // cut off
    }
}
