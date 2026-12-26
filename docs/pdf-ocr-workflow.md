# Searchable PDFs on local storage

Install the [standalone PDF OCR command](../cli/pdf-ocr/README.md) on the machine with the PDF. Running `pdf-ocr issue.pdf` creates `issue.searchable.pdf`. Use `pdf-ocr --in-place issue.pdf` to update the file already catalogued. The PDF reader can search and select text in the resulting file.

## Nextcloud Local external mounts

After a same-path replacement, Files needs a new revision. For an immediate refresh run the following against the Nextcloud user path, including the mount name.

```sh
php occ files:scan --path="/USER/files/MOUNT/issue.pdf"
```

Open **Shelf sync → Scan now** to refresh Library's catalogue if its file revision or metadata still shows the previous copy. Reopen the reader to load the new bytes. For unattended refresh enable **Detect changes made directly on disk** for that shelf, set an effective nonzero Library scan interval and run Nextcloud cron. The wait depends on the scan interval and the next cron run. An unchanged size and timestamp can leave the ordinary Files cache stale. The CLI advances the modification time to a different second. Compare the downloaded bytes if in doubt.

With the desktop sync client, run the CLI on the local synced PDF and wait for upload. For Nextcloud-managed internal data, download, process and replace the file through Files or WebDAV.

## Existing backups

The upgrade removes the retired OCR queues and their assessment and task records. Copies already saved in Files remain at their existing paths. For an earlier in-place replacement, open **File writes and backups** or **Retained write-back jobs** and download the retained original, or use **Restore original** when the current revision permits it. Source-file recovery uses the retained write-back receipt. Collections that depended on an OCR rule match no books until the owner updates the selection.

## Verification on Nextcloud 34.0.6

On a disposable Local mount, a 30,569-byte scan became a 42,933-byte searchable PDF in 1.53 seconds. The SSD inode and Files ETag changed. Files retained ID 76 and Library retained item 1, its linked note, list membership and stored page-2 checkpoint. The reader returned the exact replacement bytes. Chromium found “orchard keeper” through the reader's Find control.

A second rewrite took 1.61 seconds. With the fixture's six-hour schedule made due, Nextcloud cron queued and ran the Library scan. The new revision was observed 95 seconds after OCR finished, including the wait between cron invocations. This measures a due test run, not the normal six-hour scheduling interval. A stored checkpoint remains associated with the item; revision-bound reading tools may ask the reader to revisit their place after a file changes.
