from django.test import SimpleTestCase

from bank.identity import pin_is_weak
from bank.ledger import is_valid_wallet_number
from bank.shared.phone import normalize


class NumbersAndPinsTest(SimpleTestCase):
    def test_wallet_numbers_carry_a_luhn_check_digit(self):
        self.assertTrue(is_valid_wallet_number("700000000013"))
        self.assertFalse(is_valid_wallet_number("700000000014"))
        self.assertFalse(is_valid_wallet_number("700000000031"))
        self.assertFalse(is_valid_wallet_number("7000000000"))
        self.assertFalse(is_valid_wallet_number("SYS-FEES"))

    def test_weak_pins(self):
        for weak in ["000000", "999999", "123456", "234567", "987654", "543210"]:
            self.assertTrue(pin_is_weak(weak), weak)
        for good in ["246810", "135792", "908172", "112233"]:
            self.assertFalse(pin_is_weak(good), good)


class SyrianPhoneTest(SimpleTestCase):
    def test_normalize(self):
        cases = {
            "0933123456": "+963933123456", "933123456": "+963933123456", "+963933123456": "+963933123456",
            "00963933123456": "+963933123456", "0933-123 456": "+963933123456", "٠٩٣٣١٢٣٤٥٦": "+963933123456",
            "0112345678": None, "093312345": None, "+9613123456": None,
        }
        for given, expected in cases.items():
            self.assertEqual(normalize(given), expected, given)
