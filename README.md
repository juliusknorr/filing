# Filing for Nextcloud

Open a folder’s menu in Files and select **Preview names in Filing**, or open Filing and choose a folder to preview cleaner names for PDFs, JPEGs and PNGs. Filing replaces underscores and repeated spaces with single spaces and flags conflicting names. For example, `2026-12-01__Internet_bill.pdf` becomes `2026-12-01 Internet bill.pdf` in the preview.

This early read-only prototype lists one folder at a time through the signed-in user's Nextcloud WebDAV session. Select **Include subfolders** to scan nested folders, including visible mounts. Scans pause every 50 folders and stop when you leave the page. Each request reads one full folder listing and displays 50 suggestions at a time. Filing does not download document contents, rename files or contact AI providers.

## Development

Use Nextcloud 35 and Node.js 24. From your Nextcloud server directory run:

```sh
git clone https://github.com/juliusknorr/filing.git apps/filing
(cd apps/filing && npm ci && npm test && npm run build)
php occ app:enable filing
```

Run occ as the server user. Open Filing from the app menu. Try a folder containing a PDF and an image, then check in Files that their names are unchanged.

## Roadmap

Next steps include resumable background previews, optional Nextcloud Task Processing for content-aware suggestions, and reversible filing after review.

Licensed under AGPL-3.0-or-later. Based on the [Nextcloud PHP app scaffold](https://github.com/nextcloud/nextcloud-skills/tree/main/skills/nextcloud-php-app).
