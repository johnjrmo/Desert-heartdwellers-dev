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

1. Lists configured `.docx` transcript prefixes in `s3://desert-heartdwellers/Shorts/` and `s3://desert-heartdwellers/YT-videos/`
2. Searches transcript contents for your query term (case-insensitive)
3. For each match:
   - Extracts a preview with ~100 chars before and ~200 chars after the match
    - Finds a matching `.mp4` file in the corresponding video directory
   - Generates presigned URLs for both files (1-hour expiry)

### MP4 Matching

The system looks for MP4 files in the same S3 directory as the text file with a matching base name. For example:

```
Shorts/
├── 2026 Texts/
│   └── episode-1.docx
└── Shorts 2026/
    └── episode-1.mp4

YT-videos/
├── 2026 DHD Docs/
│   └── episode-2.docx
└── 2026 DHD/
    └── episode-2.mp4
```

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

- First search may take a few seconds while listing S3 files
- Results are cached during the search session
- Presigned URLs expire after 1 hour
- For large numbers of files, consider adding pagination

## Future Enhancements

- [ ] Search result pagination
- [ ] File name filtering
- [ ] Advanced search (phrase search, boolean operators)
- [ ] Dark mode
- [ ] Direct MP4 preview/player
- [ ] Search history
- [ ] Regular expression support
- [ ] Cache file listings for faster searches
