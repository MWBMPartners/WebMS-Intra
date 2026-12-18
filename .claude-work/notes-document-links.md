# Notes for parent: document links (SharePoint / OneDrive / Google Drive)

Built: `Portal\Core\DocumentLinks` (ONE judge of a share address; check(), openAddress(), serviceForHost()), migration 390 (+ full_schema.sql: tblDocuments.kind/linkUrl/linkService, default 'file'),
upload.php link mode (fileName/filePath '' and fileSize 0 for a link; no file function in that branch), library icon + open button (target _blank, rel noopener noreferrer),
download.php redirects a link row ONLY via DocumentLinks::openAddress() and refuses an empty filePath (an empty path would have pointed at the folder itself), event.php hides "0 KB",
api/list.php returns kind/linkUrl/linkService, OutsideServices::USED_BY_ORGANISATION['documentLinks'] (from 'browser', setUp 'organisation'), check_outside_hosts_named.py PER_FILE lines
+ "ms" added to REAL_TOP_LEVEL (so 1drv.ms is read as a host). Test: tools/document-links-selftest.php (91 checks, no DB).

Facts for CLAUDE.md / DEV_NOTES:
- There is NO per-document audience in tblDocuments: visibility = siteID + isPublished + isDeleted (every listing query). A linked row is an ordinary row so it obeys it by construction; the self-test reads that from the code.
- Erasure: an upload is NOT removed when its uploader is erased (catalogue decision 'unlink' on uploadedByID: the document stays, the uploader is detached). A link row behaves identically; no catalogue/DataKinds/AccountMerge change was needed. (The brief said "clear the link as an upload's file would be removed": uploads are not removed, so mirrored as-is.)
- API create/update/delete are unchanged: create is file-only; links are added in the page. api-spec.json item schema for the list is a free object, so not edited (consider a sentence about kind/linkUrl).
- Backups: link rows are ordinary table rows, nothing on disk.
- Not tested against a real database or browser (no MySQL here).
- Decision for owner: linking is admin-only (same gate as upload). A link's title is never fetched (default "File in SharePoint" etc.).
