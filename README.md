# Filing for Nextcloud

Filing suggests a clear name and a folder for PDFs, JPEGs and PNGs that arrive in folders you choose. You check the suggestion and file the document with one click. Archived documents become searchable by their text.

## Inbox

Choose a folder to watch when you open Filing for the first time, or later under **Settings → Watched folders**. Up to 20 folders per account can be watched. The Inbox lists the documents directly in all of them, the newest first, with the new name, the destination and the current name. It shows 50 at a time and at most 500. While it is open it checks for changes every 15 seconds.

- **File** moves and renames one document.
- Tick several documents and choose **File N documents**. Only ticked documents are filed, one after another. A document that cannot be filed stays in the list with the reason. **Stop** ends the run after the current document.
- Documents without a folder show **Review** and cannot be ticked.
- **Undo** in the notification moves the documents back. Older actions are in **History**.

The default name replaces underscores and repeated spaces with single spaces. `2026-12-01__Internet_bill.pdf` becomes `2026-12-01 Internet bill.pdf`. A filed document stays out of the Inbox while its file ID, path and revision match the last action. Undo or an external edit makes it appear again.

To see a single folder, open its menu in Files and select **Preview names in Filing**. It does not have to be watched. Subfolders are not included.

### Review

Select a document to see its pages next to its name and folder. Tap one of up to three suggested folders, or pick any other with **Other folder**. After **File** the next document opens. Drafts stay while you look at other documents or pages. They are lost when the file changes, when you switch to another folder or reload the page. The menu next to **File** contains:

- **Create rule** for documents directly in a watched folder
- **Keep in this folder** to change only the name
- **Suggest again with AI**, see below
- **Open original**

On small screens the form comes before the preview. The preview reads the document directly from Nextcloud in your browser and does not submit an AI task.

### Suggested folders

Filing suggests the folder that holds more than half of the documents from the same sender, at least two, and shows how many. If the type is known, documents of that type count first. Otherwise it suggests a folder named after the sender or the type, including plurals and English and German names. Date folders count as their parent. This uses the index of your archive folders, so add them under **Settings → Archive folders** first. Without them only the subfolders of the document's folder are compared. If several folders fit, you pick one. Watched, shared and read-only folders are never suggested. These suggestions are calculated on your server. AI can add more if you turn it on, see below.

### Moving files safely

Moves require private, owner-matched WebDAV metadata on the file and both directory paths. Shared paths and other mounts are unsupported. These checks happen before the request and cannot prevent simultaneous permission changes. Filing checks the file ID and ETag, then requests a conditional WebDAV move with overwrite disabled. **History** records per-account paths, file ID, revision and time for verified changes. Use **Undo** on the latest action for a document. The original name must be free and the document unchanged. Reversals appear as separate records. History is kept until removed from the database.

Filing saves a pending entry before moving. Opening Filing or History and the five-minute recovery job check pending entries against the destination file ID and revision. Recovery never repeats a move. An unresolved operation becomes unverified after ten minutes and requires inspection in Files. A network interruption can occur after the move succeeds.

## Documents

Choose **Settings → Archive folders → Add archive folder** to index private folders that you own. Up to 20 can be selected. They are independent of watched folders. Subfolders are included by default and overlapping folders share a record per user and file ID.

Configure Nextcloud cron or choose **Index now** in Settings. New, changed, moved and deleted files are queued as they happen. A five-minute job works through the queue for up to two minutes per account. Every entry is also checked again within two days to catch missed changes. Pausing keeps the results. **Rescan and retry** checks everything and retries failures. Unreadable PDFs and images can still be found by filename. List and grid support sender, type, month, tag and folder filters, 50 documents at a time. Sender, type and folder filters offer the 500 most frequent values. Sender and type are local guesses. Edit the details to correct metadata without changing the source file. Edited values are used for filters, sorting and search. **Duplicates** finds identical files up to 256 MiB, and documents with the same sender and reference, anywhere in the archive and compares two of them side by side. Enter dates as YYYY-MM-DD. Amount is entered manually.

The database and its backups contain extracted document text, metadata and first-page previews. Removing a folder purges records outside the remaining sources without deleting files. Access and membership are checked for every document shown. Totals and filter options can lag until the next background run.

Save a search with its filters and sort order using the filter icon above the results. Saved filters appear below **Documents** and, like your indexed documents, in Unified Search.

## Settings for watched folders

**Edit** on a watched folder contains the AI switch, its rules, the import from Mail and **Stop watching**. Each watch tracks a folder ID, not just its name. Stop watching removes the folder from the Inbox and deletes its rules without changing files.

### Import from Mail

Open **Settings → Edit → Import from Mail** for a watched folder. Select a mailbox you own and enable automatic imports. Each watched folder can follow one mailbox. Nextcloud cron processes messages reported by Mail’s incremental IMAP sync after opt-in. There is no historical scan. Moving old messages into the mailbox can also trigger imports. Stop automatic imports or stop watching to invalidate queued work.

For a single message, paste the address from an open Mail thread on this server, preview the attachment names and confirm the selection. Only the message identified by the URL is read. Both modes accept named PDF, JPEG and PNG attachments up to 20 MiB each, skip inline parts other than PDFs and remember content hashes per user and folder even after files move. Existing names get a numbered suffix. Choose a trusted mailbox and check sharing permissions and filing rules before enabling imports.

The optional integration depends on Mail’s internal sync event and services (inspected at nextcloud/mail d5de6ce). No credentials are stored by Filing. Mail loads attachments before the size check. Filing checks the Mail event, service methods and attachment properties it uses. These checks detect missing interfaces and incompatible argument counts. They cannot detect every change in Mail’s behavior.

If an import fails, the Inbox and the watched folder in Settings show a warning. Nextcloud cron retries after at least one, five and thirty minutes. After the last attempt, restore access and choose **Import from Mail → Retry failed imports**. An import that was interrupted, for example because PHP ran out of memory, is listed as failed after one hour and is not retried automatically. If the message is gone, choose **Dismiss failed imports**. Stopping imports clears failed jobs from the list and invalidates queued attempts.

The same dialog lists the last 20 attachments that automatic imports skipped because they are larger than 20 MiB or not a supported file. Ignored inline parts and mail signatures are not listed. Mail does not pass on inline PDFs without a file name.

For a permissions regression test, give a separate test account with no mailboxes an unwatched Scans folder. Run `node tests/browser/mail-access.mjs` with `NC_URL`, `NC_USER`, `NC_PASSWORD` for that account and `NC_PRIVATE_FOLDER_ID`, `NC_PRIVATE_BOX_ID`, `NC_PRIVATE_MESSAGE_ID` for a different user’s private test data. The test watches the test account’s Scans folder and removes the watch on success.

### Automatic filing

Each watched folder supports up to ten rules. Existing prefix rules continue to work. Open **Settings → Edit → Rules** and choose **Add rule**, or open a document in the Inbox and choose **Create rule** in its menu.

Filing suggests words locally. With a Nextcloud text provider, **Suggest words with AI** sends the filename or the first 2,000 characters of extracted text, plus candidate words, to that provider. Only a list of one to four words drawn from those candidates is accepted. No destination paths or executable rules are sent or accepted through this feature.

**Suggest rules** proposes rules from folders that already hold nearly all documents of a sender, and changes nothing until you review and save one.

Check the matching examples in the folder, edit the words and choose a destination. **Enable automatic filing** saves the conditions and folder ID. Every word must occur as a whole word in the selected source, ignoring order and case. For example, “telekom internet” matches both `Telekom_Internet_May.pdf` and `Internet-2027-TELEKOM.pdf`. Use the pencil to edit a rule and **Save changes** to replace it. The trash button asks for confirmation before removing a rule. Changes affect future uploads only. If another session changes the same rule, reopen it to edit the latest version.

Background matching is entirely local and needs no AI. Rules apply to newly created PDFs and images directly inside the watched folder, uploaded as the owner. The filename is preserved by default. Choose a trusted inbox and specific words.
For numbered scans, choose **Read document text with local OCR** in the example editor. Check the recognized words against the example before enabling the rule. Filing uses embedded PDF text first, then Tesseract for pages without letters and for JPEG or PNG images. Pages with a partial text layer may miss scanned words. Only the rule words are saved. Extraction uses temporary files, removed after processing.

A rule can combine up to ten conditions on the file name and document text. Choose whether all or any of them must match. **Does not contain** conditions always apply and block a document if any of their words occurs. Every rule needs at least one condition that is not an exclusion. OCR can miss words, so test exclusions on document text before relying on them.

Set a priority from 1 to 9 to decide between overlapping rules. The highest matching priority wins, and existing rules have priority 5. If several rules tie at the highest priority, the document stays in the Inbox. It also stays there if a rule needs document text that cannot be read, unless a rule with a higher priority already matches. Use the switch in the list to turn a rule off without deleting it.

### Nextcloud tags and date folders

Choose up to ten existing, assignable Nextcloud tags in the rule editor. Filing checks permissions again before filing and adds the tags after a successful move. Existing tags are preserved. Undo restores the original path and keeps tags and created folders. Moving and tagging are separate operations. A tag service failure after a move can leave the file in its destination without the requested tags.

For content rules, choose **Year** or **Year / Month** to create subfolders under the selected destination. A document dated 23.12.2026 goes to `2026/12` with monthly grouping. Choose the sender's folder as the base for a sender-specific rule. Missing or ambiguous dates, unavailable tags, watched or shared subfolders and filename collisions leave the upload in the inbox.

### Optional automatic renaming

In a document text rule, enter a pattern such as `{date} - Nordlicht - {number}`. The example previews the new name. Filing moves and renames a matching upload in one operation, preserving its extension. Use letters, digits, spaces, underscores and hyphens with at least one of these fields.

- `{date}` requires one distinct calendar date in YYYY-MM-DD or D.M.YYYY format and outputs YYYY-MM-DD.
- `{number}` accepts a single invoice identifier containing digits, optionally letters and hyphens, after labels such as Invoice number, Invoice #, Rechnungsnummer or Rechnungs-Nr.

Missing or ambiguous required fields and existing destination names leave the file in the Inbox. OCR can misread identifiers, so check examples before enabling a rule.

### Local extraction requirements

Install Debian packages `poppler-utils tesseract-ocr tesseract-ocr-eng tesseract-ocr-deu coreutils util-linux` on both web and cron hosts. The PHP process needs proc_open, a writable temporary directory and the tools under /usr/bin. Limits are 50 MiB for PDFs, 10 MiB for images, 64 KiB of text and about 24 seconds per file. If the time runs out, the pages read so far count as partial text. Filing reads the first six pages of longer PDFs and skips pages without text. Search, folder suggestions and AI use this partial text. Rules do not, because a missing page could contain an excluded word or a second date. They need readable text on every page and at most six pages. The same applies to documents **Suggest rules** learns from. Text is only extracted when it can change the result or when the selected rule uses it for names or date folders. Other uploads then stay in the Inbox.

Nextcloud queues a job for each matching creation event. Run Nextcloud cron regularly. Existing files, edits, public uploads and missed events stay for review. Disabling a rule or stopping the watch invalidates queued work. To pause execution server-wide, set `occ config:app:set filing pause_automatic --value=1` and use 0 to resume. Files skipped while paused stay for review.

The job checks owner, mount, sharing, revision, rule version and destination conflicts. It serializes Filing jobs by target. Use a dedicated destination folder. Nextcloud's native move API does not expose an atomic no-overwrite option, so a separate writer racing the final existence check remains a risk. No permanent copy of document contents is made.

## Testing and applying rules

Choose **Test rules** above the rules of a watched folder. Filing checks direct PDF, JPEG and PNG children sequentially using the same evaluator as the background job. Preview does not create folders, change tags or move files. Duplicate proposed paths are blocked. Only ready rows are selectable and none are selected initially. Choose **File selected**, review the count and confirm. The server recomputes each selection and verifies the revision, source, rules, tags and destination before applying. Stopping leaves completed moves in place. Use History to undo individual moves. The browser must remain open and batches are not atomic.

## Optional AI classification

Enable a Nextcloud Task Processing text provider (core:text2text) and configure background jobs. Choose **Suggest again with AI** in the menu of an open document. With core:image2text:ocr available, Filing requests OCR for that file and supplies up to 8,000 characters from the start and end to the text provider. Without OCR, it uses the file name. Both include folder names, see below. Everything else works without either provider.

Configured providers may send data outside Nextcloud. Check their privacy and retention settings before classifying personal documents. The category and proposed title remain suggestions until reviewed. Classification itself never renames a file. Filing deletes the tasks after reading the answer, because they contain the text. If you leave the page before that, the task runs on and Nextcloud keeps it until its own cleanup.

### In the background

Turn on **Suggest type, name and folder with AI** for a watched folder in Settings. It is off by default, and states first how many documents are already there. These are sent as well, behind new documents and with at most half of the daily limit. New uploads and Mail imports follow within a few minutes, unless a rule files them. Files moved into the folder are sent, too, because rules only see new files. That includes documents that return through Undo. The Inbox shows the suggestions. Nothing is renamed or moved until you file it.

AI suggests up to three folders, the best first. If none fits, it can propose one new folder, marked **New**. A clear match from your archive stays first. Filing accepts only folders it knows and you can file to, and a new folder only directly below one of them. A new folder is never preselected or filed from the list, and is created when you choose **File**. Undo keeps it.

Filing reads the text on your server and sends up to 8,000 characters of it, without the file name, path or account name. The prompt also contains the paths of up to about 50 folders: up to 30 whose names occur in the text, the one with other documents of the sender, and up to 20 at the top of your archive folders. Shared and watched folders are left out, but subfolders of a watched folder can be included. Documents without readable text, shared files and files on other mounts are not sent. The provider may see personal data in the text. Filing deletes its finished tasks from Nextcloud, because they contain this text. Suggestions are removed when the file changes, moves or is deleted, when you switch the setting off, and after 90 days. Text that was already sent cannot be recalled.

At most 50 documents per account are sent each day (UTC), including retries. The rest waits. Change the limit for all accounts, or use 0 to switch the feature off:

```sh
php occ config:app:set filing ai_daily --value=50
```

At most 5 tasks per account and 20 per server wait for an answer at the same time. A failed task is tried once more. `pause_automatic` also pauses sending. Background jobs must run, and a Task Processing worker makes answers arrive sooner.

To use improvements for documents that were already processed, switch this on for the server. It is off by default:

```sh
php occ config:app:set filing reevaluate --value=1
```

After an upgrade that changes the AI prompt or the text recognition, Filing then sends files that were already processed to the AI provider again, without asking the users. This only covers folders where AI is still on, and results from the last 90 days. The earlier suggestion stays until the new one arrives. New files go first, and repeated files use at most half of the daily limit. If the text recognition changed, Filing also reads all documents in your archive folders again on your server. Manual edits stay. Paused libraries follow within two days after they are resumed. Other upgrades change nothing. To start this without an upgrade, set `ai_revision` for AI or `text_revision` for Documents to 0. The next background job then begins:

```sh
php occ config:app:set filing ai_revision --value=0
```

## Development

Use Nextcloud 35 and Node.js 24. From your Nextcloud server directory run:

```sh
git clone https://github.com/juliusknorr/filing.git apps/filing
(cd apps/filing && npm ci && npm test && npm run build)
php occ app:enable filing
```

Run occ as the server user. Open Filing from the app menu. Try a folder containing a PDF and an image, then check in Files that their names are unchanged.

## Roadmap

Next steps include rules learned from the documents you file.

Licensed under AGPL-3.0-or-later. Based on the [Nextcloud PHP app scaffold](https://github.com/nextcloud/nextcloud-skills/tree/main/skills/nextcloud-php-app).
