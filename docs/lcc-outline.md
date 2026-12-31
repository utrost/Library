# Browse Library of Congress classifications

Open **Discover → Classifications** and select **Library of Congress Classification**. Each heading shows its notation, English caption and publication count. Open a heading to see its immediate children, or select **Show publications** to see books at that heading and below it. A shelf or shared-folder selection carries through to the results. Browser Back returns to the same heading or search.

The pilot covers four headings in Class Q. **Exact outline notation**, **Broader heading only** and **Unmatched recorded codes** link to the corresponding publications. A book with several recorded codes can appear in several categories. Each count includes a publication once. For shared catalogues, **Verified so far** counts only books checked for this reader. **Continue counting** reads another permission-checked window.

The existing **Classification** filter still selects a recorded value, including its description. A saved branch filter identifies the edition and heading. Catalogue indexing uses derived database rows and does not edit recorded metadata or book files.

## Source and coverage

The English pilot uses four short headings, their notations and parent relationships from pages 1 and 4 of the Library of Congress Class Q outline. The edition identifier is the original retrieval date, **2026-12-25**. The PDF was retrieved again on 2026-12-31. Both copies had SHA-256 digest `34db61d912e62aa3220052e6bfb5ee64d253ee1629fdd6b24aedbf4a5c4d5fcd`. The selection uses factual boundaries and short headings. The upstream PDF, full schedules and translations are outside this selection. [Official outline index](https://www.loc.gov/catdir/cpso/lcco/) · [Class Q PDF](https://www.loc.gov/aba/cataloging/classification/lcco/lcco_q.pdf) · [Library of Congress reuse guidance](https://www.loc.gov/legal/security-copyright-and-privacy/understanding-copyright/) · [US Copyright Office guidance](https://www.copyright.gov/help/faq/faq-protect.html)

A qualified recorded value begins with `LCC:`. Letter case and spacing between letters and numbers do not affect matching. The optional description after the editor's em dash stays in the catalogue. For a numerical notation, the mapper follows the deepest published containing range in the qualified pilot. Endpoints are inclusive.

| Recorded value | Pilot result |
| --- | --- |
| `LCC: Q` or `LCC: QB` | Exact class or subclass |
| `LCC: QB140–237` | Exact published range |
| `LCC: QB140`, `LCC: QB200.42`, `LCC: QB237` | QB140–237, under QB1–991 |
| `LCC: QB240` | QB1–991. The narrower interval ends at 237 and the next published interval starts at 275. |
| `LCC: QA76.73` | Q, the deepest heading included for this notation |
| `QB200.42`, `DDC: 520`, or a cutter outside the supported grammar | Unmatched. The recorded value remains available through the exact filter. |

## Editions, upgrades and rollback

Reference data is installed with the app. Each edition has a dated identifier, language, official source URL, PDF digest, page references and a pinned digest of its runtime JSON. For an update, retrieve the official PDF, compare the affected indentation, captions and range boundaries, and verify reuse rights for any additional material. Package the new JSON under a new date and add its digest ahead of earlier editions in `LccOutline::EDITIONS`. Keep earlier files and identifiers for saved links and rollback. Validate the candidate by testing its mappings and upgrade on a disposable installation before release.

The runtime checks the edition digest, source identity, parent order and range containment. Overlapping sibling ranges are rejected. The existing worker sweep schedules a bounded catalogue backfill for each valid new edition. Its cursor commits with each batch. Edits and rescans maintain the installed editions under the book's normal write lock. Readers see the previous ready edition throughout an upgrade. The first installation shows the directory once its index is ready.

To roll back the default browser edition, an administrator can use Nextcloud's existing app configuration to set `library/lcc_edition` to an earlier, indexed edition date. Removing that setting restores automatic selection. Branch links retain their specific installed edition. A missing edition returns no matches for its links.

Dewey remains a separate milestone. Recorded DDC strings stay available through the exact filter. The published WebDewey schedule describes institutional uses and does not grant redistribution of the schedules in this app. [Dewey follow-up #724](https://github.com/utrost/Library/issues/724) · [OCLC WebDewey terms](https://policies.oclc.org/content/dam/legal/schedules/en_us/Schedule-08-WebDewey-EN-US.pdf)
