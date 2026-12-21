import unittest

from app.text_utils import clean_plain_text


class CleanPlainTextTest(unittest.TestCase):
    def testDecodesEntitiesBeforeRemovingTags(self) -> None:
        self.assertEqual(
            clean_plain_text("&lt;strong&gt;Santo Domingo&lt;/strong&gt; &amp; Co"),
            "Santo Domingo & Co",
        )

    def testHandlesDoubleEncodedAndMalformedMarkup(self) -> None:
        self.assertEqual(
            clean_plain_text("&amp;lt;b&amp;gt;DIMAPR&amp;lt;/b&amp;gt;"),
            "DIMAPR",
        )
        self.assertEqual(clean_plain_text("Hola <strong"), "Hola")
        self.assertEqual(clean_plain_text("<script>alert(1)</script>Texto"), "Texto")
        self.assertEqual(clean_plain_text("Fish &amp; Chips"), "Fish & Chips")


if __name__ == "__main__":
    unittest.main()
