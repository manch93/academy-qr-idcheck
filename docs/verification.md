# Verification and storage

A QR code opens `/idcheck/<card-number>`. Apache routes the request to `index.php`, which looks up the card in MySQL and evaluates its status and dates using Yerevan time. The application reads the latest imported snapshot on each request. Access stays on the Academy's network, and the admin imports a fresh Excel or CSV export when the records change.

| Route | Response |
| --- | --- |
| `/idcheck/<card-number>` | Academy-branded verification page. Valid and invalid cards return 200, missing cards return 404, and a storage error returns 503. |
| `/api/cards/<card-number>` | Optional JSON with `status`, `message`, and `photoUrl`. Uses the same status codes. |
| `/idcheck/<card-number>/photo` | Card photo when public photo display is enabled and the file is available. |
| `/idcheckadm/` | Signed-in dashboard for importing a card snapshot, managing photos, and reviewing records. The old `/idchekadm/` route remains supported. |

Photos are stored independently of card records and matched by GTK code, including leading zeros. The lookup supports JPG, JPEG, PNG, and WebP files. A photo counts as linked when any card references its GTK code, including a revoked card. When several image formats exist for one code, the card uses the latest modified file.

The admin can delete one orphan photo, selected photos on the current page, or all orphan photos across the list. The server checks the card references immediately before deletion. Imports, uploads, and deletions share a lock. A bulk all-pages request also checks the displayed orphan count and asks the admin to refresh if it has changed. The file metadata columns use the stored file's size and last-modified timestamp.

## Deployment checks

1. Open a known card, a revoked or expired card, and an unknown number. Check the displayed result and confirm the photo behavior matches `public_photos`.
2. Open `/idcheckadm/` and verify the dashboard. Test search, page size, and the missing-photo and orphan-photo lists with synthetic fixtures.
3. Select a full orphan page and deselect a row. Check the count and preview a file. Test the two bulk deletion modes in a disposable installation.
4. Scroll an overflowing table several times and check that the header and row dividers stay aligned. Check a narrow viewport for horizontal scrolling.
