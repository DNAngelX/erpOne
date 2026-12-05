"""Synthetic negative control for the GitHub merge gate."""

import unittest


class RequiredCheckNegativeControl(unittest.TestCase):
    def test_intentional_failure(self):
        self.fail("Gate A probe: this required check must block integration.")
