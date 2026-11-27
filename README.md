# Desert Heartdwellers Video Search

A web application to search DOCX transcripts in AWS S3, with word highlighting and linked MP4 videos.

## Features

- **Full-text search** across DOCX transcripts in the S3 Shorts and YT-videos folders
- **Word highlighting** of search matches in results
- **Preview snippets** showing context around each match
- **Direct MP4 links** to matching video files when available
- **Presigned URLs** for secure, temporary access to S3 files
- **Clean, responsive UI** that works on desktop and mobile

## Setup

### Administrator Prophetic Search Engine

The public video search continues to index only `Shorts/` and `YT-videos/`. The separate
administrator-only **Prophetic Search Engine** searches TXT and DOCX transcripts in:

- `desert-heartdwellers/come-pray-with-me/` (direct children).
- `desert-heartdwellers/Shorts/` (direct children).
- `desert-heartdwellers/YT-videos/` (direct children).
- `heartdweller-videos/` (all folders, recursively).

Each source has its own five-minute private index cache; private text is not persisted
under the web root. Four source checkboxes and All/None controls select which sources are
indexed and searched. Selections are saved per administrator, including an explicit None;
a search requires at least one source. First use defaults to all sources.

**Whole word or phrase only** is optional and off by default, with its setting saved per
administrator. When checked, `war` matches `war` but not `warning` or `warfare`;
`peace of mind` matches that complete phrase, allowing whitespace or line breaks between
its words, but not `peace of mindfulness`. Matching is case-insensitive, treats punctuation
literally and uses Unicode letters, combining marks, numbers and underscores as word
characters. Commas still separate alternative words or phrases. Unchecked searches retain
the existing partial-match behavior. Both transcript text and titles use the selected mode;
highlighting follows that search's saved mode, not later checkbox changes. Pagination and
sorting retain the mode; changing it requires starting a new search.

Administrators can expand **Add S3 source** on the search page, enter a label and an
`s3://bucket/folder/` path, and optionally select **Include subfolders**. Bucket-root paths
and folder paths without a trailing slash are accepted. Added sources are shared across
administrators; the adding administrator has the new source selected, while other saved
selections remain unchanged. Root selection without subfolders searches direct children only.
Adding a source lists at most one S3 object to verify listing access; it does not download,
modify or upload transcripts. Object-read permissions are checked when indexing or downloading.
Empty prefixes are permitted; a typo can therefore register an empty source if listing is allowed.

The service persists up to 32 additional sources in `data/prophetic-sources.json` (ignored by
Git, mode 0600), configurable with `PROPHETIC_SOURCES_PATH`. Keep this file outside any
public web root and retain it across deployments. Saves use atomic replacement; a failed save
does not publish the source. Invalid saved configuration prevents service startup rather than
silently dropping source boundaries. The full catalog is fetched server-side once per WordPress
request and governs search choices, transcript downloads and signed playback URL validation.
If the catalog is unavailable, custom-source operations fail closed and the page warns that only
built-ins are available. AWS credentials remain on the service; adding a path never grants IAM
permissions or makes its S3 objects public. The service identity needs `s3:ListBucket` and
`s3:GetObject` access (and KMS decrypt permission when applicable) for any added source.

With JavaScript, an authenticated background search appends matches to one growing list in
discovery order. It does not wait for 100 matches or for the complete index, sorting, or AI.
Short WordPress AJAX polls retrieve any available matches; bounded transport chunks are not
visible pages or a result cap. Results remain unsorted when matching finishes. The sort
control then becomes available, and only an explicit selection applies a date/title sort
to the completed snapshot. Sorting neither refreshes the index nor calls AI again.
The AI summary runs only when its toggle is selected (off for new administrators), after
matching finishes, independently of result display and sort availability.

Jobs and snapshots expire after 30 minutes and retain at most 20 recent searches. Background
work is bounded to four active searches/summaries globally and two per administrator.
Cancelling or replacing a search detaches its index observer and aborts its AI request without
cancelling another administrator's shared index refresh. Partial results survive errors but
are marked incomplete and cannot be sorted. Expired jobs require a new search.
Without JavaScript, protected POST forms retain the 100-result paginated fallback and the
same source selection. Pagination reuses its initial summary and stable snapshot.
Cold searches still require source inventory and parsing of the first matching transcript;
large DOCX documents cannot return a match before extraction finishes. No live timing
improvement is claimed until measured on the deployed host.
TXT and DOCX siblings produce one result; readable nonempty TXT takes
priority, with DOCX extraction as fallback. Zero-byte files are excluded, but there is no fixed
document-size cap for indexing or downloads and no WordPress HTTP response-size cap.
Documents are processed one at a time to reduce simultaneous large-document memory use;
unchanged entries are reused. Server memory, browser capacity and request timeouts still apply,
so large initial indexes or result pages can take longer. Failed
sources produce visible coverage warnings; previously indexed results for that source can be stale.

Every result displays the matching **Sources** checkbox label in **Source** and the date in **Recorded On**. Recording dates use validated
`recorded-date` object metadata (transcript, sibling, then selected media), a same-stem JSON
sidecar's `recordedDate` or `date`, or a strict trailing MM-DD-YYYY/MM-DD-YY filename date.
S3 upload/last-modified dates are never used as recording dates. Undated results show **Unknown**
Month-only metadata (`recorded-month: YYYY-MM`) displays as **Month YYYY**, without an
invented day. Valid full-day metadata takes precedence on the same object. Source precedence
is retained: a preferred transcript's month-only date is not replaced by a sibling's date.
For sorting only, month-only entries use the start of that month; the displayed precision
remains month-only. JSON sidecars may also provide `recordedMonth`.
and sort last. Available sort modes are newest first, oldest first, title A-Z, and hits (most
first; ties fall back to newest first); the selection is remembered per administrator. Dates are formatted without timezone day shifts.

Every result also shows **Hits**: the total occurrences of all comma-separated terms in the
transcript text and title, using the same whole-word or partial-match mode as the search.

Media is associated only in the same bucket and folder, by exact stem first and an unambiguous
normalized title fallback. Nonempty MP4 wins over MP3. The page shows one **Play Video** or
**Play Audio** action. **Watch on YouTube** is also shown when validated original YouTube
metadata is available and there is no MP4; MP3 playback does not hide the YouTube option.
Documents without media remain searchable. TXT downloads for DOCX-only entries contain extracted
text; DOCX downloads return the original formatted document. Every operation carries bucket+key.

Install `wordpress/prayer-search.php` into WordPress `wp-content/mu-plugins/`. Administrators
then use **Prophetic Search Engine** in the dashboard. Production installs it as
`wp-content/mu-plugins/dhd-prayer-search.php`. Search, downloads and playback enforce
`manage_options` and WordPress nonces. The internal `dhd-prayer-search` slug, `/api/prayer`
routes and existing token settings remain compatible. No public shortcode or browser-side
service token is provided. Playback resolves an indexed document through a protected endpoint,
then redirects to a five-minute signed S3 GET URL with inline content type and native range
support. This URL is a short-lived bearer link; bucket public access stays blocked. Responses
use private/no-store caching and WordPress sends a no-referrer policy.

Configure the same random token (at least 32 characters) as Node's `PRAYER_SEARCH_TOKEN` and
WordPress's `DHD_PRAYER_SEARCH_TOKEN` constant. Set `DHD_PRAYER_SEARCH_URL` to the server-side
API base, such as `http://127.0.0.1:3000/api/prayer`. Non-loopback connections require HTTPS.
Generate the token on the server and configure it without printing it or committing it to source
control. WP-CLI's `config set` can print secret values: suppress its output when configuring the
token. Match the URL port to the running service (the development host uses port 3001).
Keep Node's `.env` readable only by its service account and preserve WordPress config permissions.
Restart `video-search` after configuring. Missing configuration denies all private requests.

Search responses also include a concise AI-generated topic overview. Configure `OPENAI_API_KEY`
in the Node service environment and optionally set `OPENAI_MODEL` (defaults to `gpt-4o-mini`).
Administrators can turn **AI summary** off in Prophetic Search Engine; this preference is saved
per WordPress admin account. Search results and downloads continue to work when summaries are off.
Only the query and up to five matching excerpts of at most 400 characters each are sent to the
OpenAI API; complete transcripts are not sent. Search results remain available if the key is
unset or the summary provider fails. Keep the key in the host's protected environment, never in
WordPress, the Android app, or source control. The admin page identifies the source transcripts
used for a generated overview.

Grant the server `s3:ListBucket` for the three configured `desert-heartdwellers` prefixes and
the `heartdweller-videos` bucket, plus `s3:GetObject` on those source objects. If SSE-KMS is
used, the runtime also needs the applicable key's decrypt permission. Keep S3 public access blocked.
`scripts/prophetic-search-new-bucket-policy.json` adds only read access for the new bucket.
The production runtime user is `arn:aws:iam::051438105394:user/wordpress-dev-deploy`;
this is distinct from the Mac app's `dropbox-s3-sync` identity.
Exclude WordPress admin and admin-post requests from all CDN/page caches. Private responses send
`Cache-Control: private, no-store`; each download is proxied through an authenticated admin handler.

Validate with `node --test` and `php wordpress/prayer-search.test.php`.
Deploy `prophetic-index.js` and `prayer-search.js` alongside the private router source wiring
in `server.js` and the WordPress plugin. `scripts/deploy-prophetic-search.sh` runs from a protected
staging folder, validates syntax, backs up deployed code, replaces only the private router line
in the existing server, and restarts `video-search`. It rolls back deployment failures.
`scripts/verify-prophetic-wordpress.php` checks live admin rendering via WP-CLI while restoring
saved admin preferences. No development server is used.

Source-management deployment (2026-11-10): administrator Add S3 source form, shared persistent
catalog and scoped download/playback validation installed. Backup:
`/home/bitnami/prophetic-search-backup-20261110-171451`; staging:
`/home/bitnami/prophetic-sources-stage-20261110`. Live WordPress form/catalog, authenticated
duplicate detection and invalid-nonce rejection passed. Installed production code with real
S3 listing access accepted an empty prefix, saved configuration mode 0600, rejected duplicates,
restored the registry after reload and returned zero matches with AI disabled. That persistence
test used disposable configuration, not the live catalog; no test sources or S3 objects were left.
`scripts/verify-prophetic-sources.php` repeats the live form checks with a temporary admin session.
Public site, health and shorts library remained HTTP 200; anonymous registration returned 403.

Progressive search deployment (2026-11-10): growing discovery-order list, completion-gated
manual sorting, saved four-source filters and opt-in asynchronous AI installed in production.
Backup: `/home/bitnami/prophetic-search-backup-20261110-162053`; staging:
`/home/bitnami/prophetic-progressive-stage-20261110`. Real authenticated WordPress AJAX
returned cold matching rows after 1.27 seconds while indexing continued. The large serial cold
build took roughly 18 minutes; subsequent all-source `mercy` verification indexed 3,945
documents and retrieved 1,147 matches in 1.63 seconds, with first rows in 0.30 seconds.
One object group reported no readable transcript:
`heartdweller-videos/How To Handle an Assignment of Divisionblrb`; all sources were accessible.
Live manual sort, selected-source/None, AI-off, cross-admin denial, anonymous denial,
progressive bootstrap and POST fallback checks passed. Verification restores preferences and
destroys its temporary administrator session. Public health/library checks remained 200.
`scripts/verify-prophetic-progressive.php` is a production-only WP-CLI AJAX smoke test;
place it outside the web root where the WP-CLI daemon account can read it. Its cold-build
deadline is 30 minutes. No transcript objects, IAM settings or service credentials were changed.

Production deployment (2026-11-09): renamed admin page, multi-source DOCX/TXT index, recording
dates/sorting, and protected MP4/MP3 playback installed. Backup:
`/home/bitnami/prophetic-search-backup-20261109-172805`; staging:
`/home/bitnami/prophetic-search-stage-20261109`. Verified 758 indexed transcripts across all three
accessible `desert-heartdwellers` prefixes; query `mercy` returned 226 matches. Initial build took
53 seconds. Authenticated search/sorts, AI overview, TXT/DOCX downloads, MP4 and MP3 range GETs
(206), WordPress rendering and anonymous playback denial (403) passed; public health/libraries
remain 200. The administrator subsequently granted `wordpress-dev-deploy` read access to
`heartdweller-videos`; all four sources are available. Verified 3,920 indexed transcripts,
new-bucket TXT/DOCX downloads and MP3/MP4 range playback. The former 5 MB document and 100-match
limits were removed in a follow-up update to support compiled message documents.
No S3 objects or IAM policies were changed by the deployment tools.

Development deployment (2026-10-26): plugin and protected Node routes installed on
`dev.desertheartdwellers.org`. Public health is 200, unauthenticated prayer API access is 403,
and project source paths are 404. Prayer S3 read permission is granted and web-runtime search
is verified. Bitnami PHP may resolve the persistent `/bitnami/wordpress/wp-config.php` while
WP-CLI reads `/opt/bitnami/wordpress/wp-config.php`; both need matching prayer constants.
PHP-FPM was restarted after synchronizing those settings. Production is unchanged.

Production deployment (2026-10-27): administrator Prayer Search is available at
`https://www.desertheartdwellers.org/wp-admin/admin.php?page=dhd-prayer-search`.
Both Bitnami config copies use a fresh production-only token and the loopback Node port 3001.
Verified 40 indexed transcripts, authorized search/download, highlighted previews, YouTube source
links, anonymous API/download denial (403), and public Video Search availability (200).
Protected host backups: `/home/bitnami/prayer-production-backup-20261027-140130` and
`/home/bitnami/prayer-production-code-backup-20261027-140130`.

Prayer results include **Watch on YouTube** when TXT object metadata contains a validated
`youtube-video-id` and `youtube-start-seconds`. This opens the capture start, not the exact search
hit timestamp. Older files without source metadata remain searchable without a video link.
`node scripts/backfill-prayer-sources.js` dry-runs exact completed-batch filename matches;
`--apply` preserves the TXT body while adding source metadata. It requires GetObject and PutObject
on the prayer prefix. The local dropbox-sync profile currently lacks the required read permission.

Historically prayer TXT objects were the sole search source; Prophetic Search Engine now also
indexes DOCX documents in the configured sources. Each prayer transcript has a formatted DOCX sibling,
available through the administrator-only **Download DOCX** action; future Video Manager uploads
create both files and preserve matching YouTube and recorded-date metadata. To backfill missing
siblings, compile and run `video-scheduler/Scripts/backfill-prayer-docx.swift` from that project:

```sh
swiftc Sources/VideoScheduler/Services/DocxTextWriter.swift \
    Sources/VideoScheduler/Services/RecordedDate.swift \
    Scripts/backfill-prayer-docx.swift -o /tmp/backfill-prayer-docx
/tmp/backfill-prayer-docx
```

The default run only lists missing files. Add `--apply` to create them; uploads are conditional
and do not replace existing DOCX or TXT objects. The 2026-10-28 backfill created the missing
copies, leaving 86 TXT and 86 DOCX files. Development and production Prayer Search both serve the
protected DOCX download; backups are `/home/bitnami/prayer-docx-dev-backup-20261028-160004` and
`/home/bitnami/prayer-docx-production-backup-20261028-160456`.

### Prerequisites

- Node.js 14+ installed
- AWS credentials configured with access to the S3 bucket
- Access to the `desert-heartdwellers` S3 bucket

### Installation

1. Install dependencies:
```bash
npm install
```

2. Set up environment variables (optional, uses defaults):
```bash
cp .env.example .env
```

Edit `.env` to customize:
```
PORT=3000
AWS_REGION=us-east-1
AWS_PROFILE=dropbox-sync
```

### Running the Server

```bash
npm start
```

The server will start on `http://localhost:3000`

## Usage

1. Open your browser to `http://localhost:3000`
2. Enter a search term (word or phrase)
3. Click "Search" or press Enter
4. Results show:
    - **File title** - name of the transcript file
    - **Text preview** - snippet with your search term highlighted in yellow
    - **Download DOCX** - direct link to download the transcript
    - **Play Video** - link to the matching .mp4 file (if found)

## How It Works

### Search Algorithm

1. Refreshes configured DOCX and MP4 inventories from `s3://desert-heartdwellers/Shorts/` and `s3://desert-heartdwellers/YT-videos/` every five minutes
2. Loads changed DOCX files, extracts their text, and stores the search index on disk; unchanged transcript text is reused
3. Searches indexed transcript contents for your query term (case-insensitive)
4. For each match:
   - Extracts a preview with ~100 chars before and ~200 chars after the match
    - Finds a matching `.mp4` file in the corresponding video directory
   - Generates presigned URLs for both files (1-hour expiry)

### Video Details (title, topic, date)

Video Manager writes a JSON file beside each MP4 (`episode-1.json` next to `episode-1.mp4`) with a
`title`, `topic`, `date`, and `description`. The server lists these `.json` files with the videos, caches them with the
search index, and matches search terms against the title, topic, description, and date (ISO or spelled out, such as
"April 2, 2026") as well as the transcript. Results show the topic, date, and description. Videos without a JSON file
search as before. `/api/health` reports `indexedVideoDetailsCount`.

### MP4 Matching

The system looks for the MP4 in the same S3 folder as the text file with a matching base name (ignoring case, punctuation, and a trailing "EDITED"). Each library is one flat folder holding its MP4, DOCX, and JSON files side by side, with no year subfolders:

```
Shorts/
├── episode-1.docx
├── episode-1.json
└── episode-1.mp4

YT-videos/
├── episode-2.docx
├── episode-2.json
└── episode-2.mp4
```

Only files directly inside `Shorts/` and `YT-videos/` are listed, so leftovers in old per-year subfolders are ignored. A title used in more than one year is stored with the year added, such as `episode-3 (2024).mp4`. A video that has a JSON file but no DOCX still appears in results when the search matches its details.

## S3 Permissions

Your `dropbox-sync` IAM user needs these permissions:
- `s3:ListBucket` on `desert-heartdwellers`
- `s3:GetObject` on the configured `Shorts/*` and `YT-videos/*` prefixes

(These are already configured in your AWS setup)

## Architecture

```
Frontend (index.html)
    ↓
Express Server (server.js)
    ↓
AWS SDK
    ↓
S3 Bucket (desert-heartdwellers)
```

## Troubleshooting

### "Command not found: npm"
Install Node.js from https://nodejs.org/

### "Error: Could not resolve credentials"
Ensure your AWS credentials are in `~/.aws/credentials` and the `dropbox-sync` profile is configured.

### No search results
- Check that DOCX transcript files exist in the configured S3 prefixes
- Try searching for common words that should be in the files
- Check server logs for any S3 errors

### MP4 links not appearing
- Ensure MP4 files are in the corresponding video directory
- Check that the base file names match (e.g., `episode-1.docx` and `episode-1.mp4`)

## Performance Notes

- The first index build downloads and parses all configured DOCX files; subsequent searches use the persisted index
- S3 inventory is refreshed every five minutes, and only new or changed DOCX files are downloaded and parsed
- Index refresh fetches changed DOCX files with a bounded concurrency of four
- Search progress counts DOCX transcripts only; MP4 files are inventoried for matching links
- `/api/health` reports the indexed DOCX count and last successful index refresh
- Logs report S3 inventory, DOCX fetch/parse, and indexed search timings
- Presigned URLs expire after 1 hour

## Future Enhancements

- [ ] Search result pagination
- [ ] File name filtering
- [ ] Advanced search (phrase search, boolean operators)
- [ ] Dark mode
- [ ] Direct MP4 preview/player
- [ ] Search history
- [ ] Regular expression support
