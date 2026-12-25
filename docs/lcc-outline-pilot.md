# Library of Congress Classification outline pilot

Use the Library of Congress Classification Outline to supply broader English-language headings for recorded LCC codes. The pilot fixture covers one branch of class Q. The Library of Congress publishes the class index and the linked outline PDFs. The English PDF for Q was retrieved on 2026-12-25. Its URL, SHA-256 digest and printed headings are recorded in the [fixture](../tests/fixtures/classification/lcc-outline.json). [Official outline index](https://www.loc.gov/catdir/cpso/lcco/) · [Class Q outline](https://www.loc.gov/aba/cataloging/classification/lcco/lcco_q.pdf)

## Reading the examples

Page 1 places subclass QB (Astronomy) under class Q (Science). Under the QB heading on PDF page 4, indentation places QB140–237 inside QB1–991. Read the letters together with each numeric range and use inclusive numeric boundaries. Labels alone cannot identify nodes because the subclass and its encompassing range share a label.

| Recorded value | Deepest supported heading in this fixture |
| --- | --- |
| Q | Science |
| QB | Astronomy, subclass |
| QB140 or QB237 | Practical and spherical astronomy, including both endpoints |
| QB200.42 | The same range. The outline gives no heading for this individual number. |
| QB240 | Astronomy, QB1–991. The outline has a gap between QB237 and QB275. |
| DDC 520 | Outside the LCC scheme. The recorded Dewey value remains available to exact filters. |

These are synthetic lookup examples. A containing range describes a broader topic. It does not establish that a specific call number has been assigned. Keep the original value for exact filtering, including decimals. Report uncovered codes at their last supported ancestor, or as outside pilot coverage if there is none. For overlapping candidate ranges, follow the published indentation. If two siblings could both match, report ambiguity with both candidates and stop at their common parent. Bracketed endpoints, cutters and translations need separate evidence before extending this pilot.

## Reuse and updates

The repository may store and redistribute this small selection of factual identifiers, boundaries, short headings, and project-authored examples with attribution to the Library of Congress. The source PDF is retrieved separately for verification. The basis for this limited selection is the U.S. Copyright Office's guidance on facts and short titles. The Library's site-wide terms provide no blanket permission for a bulk copy. Full schedules, translated captions and third-party material require their own source and rights review before packaging. [Copyright Office guidance](https://www.copyright.gov/help/faq/faq-protect.html) · [Library of Congress reuse guidance](https://www.loc.gov/legal/security-copyright-and-privacy/understanding-copyright/)

From the repository root, reproduce the examples with Python 3, curl and Poppler.

```sh
curl -fL https://www.loc.gov/aba/cataloging/classification/lcco/lcco_q.pdf -o /tmp/lcc-q.pdf
python3 tests/test_lcc_outline_fixture.py /tmp/lcc-q.pdf
```

Open PDF pages 1 and 4 and trace QB200.42 and QB240 by hand. Record the last supported range for each on [issue #720](https://github.com/utrost/Library/issues/720). On a digest change, compare the affected headings, indentation, endpoints and rights information before updating the retrieval date, digest and expected examples together. The offline test runs with the regular Python suite.
