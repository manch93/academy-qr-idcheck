# Verification and storage

A QR code opens `/idcheck/<card-number>`. Apache routes the request to `index.php`, which looks up the card in MySQL and evaluates its status and dates using Yerevan time. The application reads the latest imported snapshot on each request. Access stays on the Academy's network, and the admin imports a fresh Excel or CSV export when the records change.

| Route | Response |
| --- | --- |
| `/idcheck/<card-number>` | Academy-branded verification page. Valid and invalid cards return 200, missing cards return 404, and a storage error returns 503. |
| `/api/cards/<card-number>` | Optional JSON with `status`, `message`, and `photoUrl`. Uses the same status codes. |
| `/idcheck/<card-number>/photo` | Card photo when public photo display is enabled and the file is available. |
| `/idcheckadm/` | Signed-in dashboard for importing a card snapshot, managing photos, and reviewing records. The old `/idchekadm/` route remains supported. |

The public page uses separate SVG outlines of the supplied Academy emblem and Armenian wordmark. The name keeps the letterforms and four-line arrangement of the supplied artwork. With standard motion preferences, three pieces of the emblem move into place and resolve into the complete mark. The Academy name and verification result are visible throughout. With reduced motion enabled, the complete emblem appears immediately. The result sits above any available portrait. It fits on one line at desktop card width and wraps on narrow screens.

Photos are stored independently of card records and matched by GTK code, including leading zeros. The lookup supports JPG, JPEG, PNG, and WebP files. A photo counts as linked when any card references its GTK code, including a revoked card. When several image formats exist for one code, the card uses the latest modified file.

The admin can delete one orphan photo, selected photos on the current page, or all orphan photos across the list. The server checks the card references immediately before deletion. Imports, uploads, and deletions share a lock. A bulk all-pages request also checks the displayed orphan count and asks the admin to refresh if it has changed. The file metadata columns use the stored file's size and last-modified timestamp.

## Deployment checks

1. Open a valid card, a revoked or expired card, and an unknown number. Exercise the unavailable result in a disposable installation. On desktop and a narrow viewport, check the emblem assembly, static wordmark, and Armenian status above any portrait. Confirm the photo behavior matches `public_photos`. Enable reduced-motion emulation and reload to check that the full emblem appears immediately.
2. Open `/idcheckadm/` and verify the dashboard. Test search, page size, and the missing-photo and orphan-photo lists with synthetic fixtures.
3. Select a full orphan page and deselect a row. Check the count and preview a file. Test the two bulk deletion modes in a disposable installation.
4. Scroll an overflowing table several times and check that the header and row dividers stay aligned. Check a narrow viewport for horizontal scrolling.
