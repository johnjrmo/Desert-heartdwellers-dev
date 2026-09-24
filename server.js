const express = require('express');
const cors = require('cors');
const AWS = require('aws-sdk');
const path = require('path');
const fs = require('fs');
const mammoth = require('mammoth');
require('dotenv').config();

const app = express();
const PORT = process.env.PORT || 3000;

// Create logs directory if it doesn't exist
const logsDir = path.join(__dirname, 'logs');
if (!fs.existsSync(logsDir)) {
    fs.mkdirSync(logsDir, { recursive: true });
}

// Log file path
const logFilePath = path.join(logsDir, 'server.log');

// Simple logger utility with file output
const logger = {
    _writeLog: (level, emoji, msg, data = '') => {
        const timestamp = new Date().toISOString();
        const logMessage = `[${timestamp}] ${emoji} ${msg} ${data}`;
        
        // Write to console
        console.log(logMessage);
        
        // Write to file
        fs.appendFileSync(logFilePath, logMessage + '\n', { encoding: 'utf-8' });
    },
    info: (msg, data = '') => logger._writeLog('INFO', 'ℹ️ ', msg, data),
    success: (msg, data = '') => logger._writeLog('SUCCESS', '✓', msg, data),
    warn: (msg, data = '') => logger._writeLog('WARN', '⚠️ ', msg, data),
    error: (msg, data = '') => logger._writeLog('ERROR', '❌', msg, data),
    debug: (msg, data = '') => logger._writeLog('DEBUG', '🔍', msg, data)
};

logger.info('Starting Shorts Search Server...');

// Middleware
app.use(cors());
app.use(express.json());

// Serve static files (HTML, CSS, JS)
app.use(express.static(__dirname));

const S3_REQUEST_TIMEOUT_MS = 15000;

// Configure AWS
const s3 = new AWS.S3({
    region: process.env.AWS_REGION || 'us-east-1',
    credentials: new AWS.SharedIniFileCredentials({ profile: process.env.AWS_PROFILE || 'dropbox-sync' }),
    httpOptions: {
        connectTimeout: S3_REQUEST_TIMEOUT_MS,
        timeout: S3_REQUEST_TIMEOUT_MS
    }
});

const BUCKET = 'desert-heartdwellers';
const mp4FilesByPrefix = new Map();
const SEARCH_PREFIXES = [
    'Shorts/2025 Texts/',
    'Shorts/2026 Texts/',
    'YT-videos/2020 DHD Docs/',
    'YT-videos/2021 DHD Docs/',
    'YT-videos/2022 DHD Docs/',
    'YT-videos/2023 DHD Docs/',
    'YT-videos/2024 DHD Docs/',
    'YT-videos/2025 DHD Docs/',
    'YT-videos/2026 DHD Docs/'
];
const VIDEO_SEARCH_PREFIXES = [
    'Shorts/Shorts 2023/',
    'Shorts/Shorts 2024/',
    'Shorts/Shorts 2025/',
    'Shorts/Shorts 2026/',
    'YT-videos/2020 DHD/',
    'YT-videos/2021 DHD/',
    'YT-videos/2022 DHD/',
    'YT-videos/2023 DHD/',
    'YT-videos/2024 DHD/',
    'YT-videos/2025 DHD/',
    'YT-videos/2026 DHD/'
];

/**
 * List all non-empty DOCX files across the configured S3 prefixes.
 */
async function listTextFiles() {
    logger.debug('Listing .docx files from S3...');
    logger.info(`S3 Search Paths: ${SEARCH_PREFIXES.map(prefix => `s3://${BUCKET}/${prefix}*.docx`).join(', ')}`);
    try {
        const objects = [];

        // Search through each configured prefix.
        for (const prefix of SEARCH_PREFIXES) {
            logger.debug(`Searching prefix: ${prefix}`);

            const params = {
                Bucket: BUCKET,
                Prefix: prefix,
            };

            let continuationToken;
            let pageCount = 0;

            do {
                if (continuationToken) {
                    params.ContinuationToken = continuationToken;
                    logger.debug(`  Fetching page ${pageCount + 1} from ${prefix}...`);
                }

                const data = await s3.listObjectsV2(params).promise();

                if (data.Contents) {
                    data.Contents.forEach(obj => {
                        // Only include non-empty DOCX files.
                        if (obj.Key.toLowerCase().endsWith('.docx') && obj.Size > 0) {
                            objects.push(obj.Key);
                        }
                    });
                }

                continuationToken = data.NextContinuationToken;
                pageCount++;
            } while (continuationToken);

            logger.info(`  Found ${objects.filter(o => o.startsWith(prefix)).length} .docx files in ${prefix}`);
        }

        for (const prefix of VIDEO_SEARCH_PREFIXES) {
            logger.debug(`Searching video prefix: ${prefix}`);
            const params = { Bucket: BUCKET, Prefix: prefix };
            let continuationToken;

            do {
                if (continuationToken) {
                    params.ContinuationToken = continuationToken;
                }

                const data = await s3.listObjectsV2(params).promise();
                if (data.Contents) {
                    data.Contents.forEach(obj => {
                        if (obj.Key.toLowerCase().endsWith('.mp4') && obj.Size > 0) {
                            objects.push(obj.Key);
                        }
                    });
                }
                continuationToken = data.NextContinuationToken;
            } while (continuationToken);

            logger.info(`  Found ${objects.filter(o => o.startsWith(prefix)).length} .mp4 files in ${prefix}`);
        }

        logger.success(`Total: ${objects.length} searchable files found`);
        return objects;
    } catch (error) {
        logger.error('Error listing files', error.message);
        throw error;
    }
}

/**
 * Get file content from S3
 */
async function getFileContent(key) {
    try {
        logger.debug(`Reading file: ${key}`);
        const params = {
            Bucket: BUCKET,
            Key: key
        };

        const data = await s3.getObject(params).promise();
        const buffer = data.Body;

        let content;

        // Check if it's a DOCX file
        if (key.toLowerCase().endsWith('.docx')) {
            logger.debug(`  DOCX file detected, parsing with mammoth...`);
            try {
                const result = await mammoth.extractRawText({ buffer: buffer });
                content = result.value;
                if (result.messages && result.messages.length > 0) {
                    logger.debug(`  DOCX parse warnings: ${result.messages.map(m => m.message).join(', ')}`);
                }
                logger.debug(`  ✓ DOCX parsed successfully (extracted ${content.length} bytes)`);
            } catch (docxError) {
                logger.warn(`  Error parsing DOCX: ${docxError.message}`);
                // Fallback: try to extract as much text as possible
                content = buffer.toString('utf-8', 0, Math.min(buffer.length, 10000));
            }
        } else {
            // Regular text file
            content = buffer.toString('utf-8');
        }

        logger.debug(`✓ File loaded: ${key} (${content.length} bytes)`);
        return content;
    } catch (error) {
        logger.error(`Error reading file ${key}`, error.message);
        throw error;
    }
}

/**
 * Find matching MP4 file for a text file
 */
async function findMatchingMp4(textFileKey) {
    try {
        const fileName = path.basename(textFileKey, path.extname(textFileKey));
        const directory = textFileKey
            .replace(/YT-videos\/(\d{4} DHD) Docs\/[^/]+$/i, 'YT-videos/$1/')
            .replace(/Shorts\/(\d{4}) Texts\/[^/]+$/i, 'Shorts/Shorts $1/')
            .replace(/[^/]+$/, '');
        const normalizedTitle = fileName
            .replace(/\s+EDITED$/i, '')
            .replace(/[^a-z0-9]+/gi, '')
            .toLowerCase();

        let videoFiles = mp4FilesByPrefix.get(directory);
        if (!videoFiles) {
            logger.debug(`Listing MP4 files for: ${directory}`);
            const data = await s3.listObjectsV2({
                Bucket: BUCKET,
                Prefix: directory
            }).promise();
            videoFiles = (data.Contents || []).filter(obj => obj.Key.toLowerCase().endsWith('.mp4'));
            mp4FilesByPrefix.set(directory, videoFiles);
        }

        for (const obj of videoFiles) {
            const videoTitle = path.basename(obj.Key, path.extname(obj.Key));
            const normalizedVideoTitle = videoTitle.replace(/[^a-z0-9]+/gi, '').toLowerCase();

            if (normalizedVideoTitle === normalizedTitle) {
                return obj.Key;
            }
        }

        return null;
    } catch (error) {
        console.error(`Error finding MP4 for ${textFileKey}:`, error);
        return null;
    }
}

/**
 * Generate presigned URL for S3 object
 */
function getPresignedUrl(key) {
    const params = {
        Bucket: BUCKET,
        Key: key,
        Expires: 3600 // 1 hour
    };

    return s3.getSignedUrl('getObject', params);
}

/**
 * Search endpoint with progress updates via Server-Sent Events
 */
app.post('/api/search', async (req, res) => {
    try {
        const { query } = req.body;

        if (!query || query.trim().length === 0) {
            return res.json({ error: 'Query cannot be empty' });
        }

        // Set SSE headers
        res.setHeader('Content-Type', 'text/event-stream');
        res.setHeader('Cache-Control', 'no-cache');
        res.setHeader('Connection', 'keep-alive');
        res.setHeader('Access-Control-Allow-Origin', '*');

        let clientDisconnected = false;
        res.on('close', () => {
            clientDisconnected = true;
        });

        performSearch(res, query, () => clientDisconnected);

    } catch (error) {
        console.error('Search error:', error);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
});

/**
 * GET endpoint for EventSource (uses query parameter)
 */
app.get('/api/search', async (req, res) => {
    try {
        const { query } = req.query;

        if (!query || query.trim().length === 0) {
            return res.json({ error: 'Query cannot be empty' });
        }

        // Set SSE headers
        res.setHeader('Content-Type', 'text/event-stream');
        res.setHeader('Cache-Control', 'no-cache');
        res.setHeader('Connection', 'keep-alive');
        res.setHeader('Access-Control-Allow-Origin', '*');

        let clientDisconnected = false;
        res.on('close', () => {
            clientDisconnected = true;
        });

        performSearch(res, query, () => clientDisconnected);

    } catch (error) {
        console.error('Search error:', error);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
});

/**
 * Perform the actual search and stream results
 */
async function performSearch(res, query, isClientDisconnected) {
    const searchTerm = query.toLowerCase();
    const results = [];
    const startTime = Date.now();

    logger.info(`🔍 NEW SEARCH: "${query}" (${searchTerm})`);

    try {
        // Send initial event
        res.write(`data: ${JSON.stringify({ type: 'started', query })}\n\n`);

        // Get list of text files
        const textFiles = await listTextFiles();
        logger.info(`📁 Processing ${textFiles.length} searchable files`);

        res.write(`data: ${JSON.stringify({ type: 'fileCount', count: textFiles.length })}\n\n`);

        // Search through each file
        for (let i = 0; i < textFiles.length; i++) {
            if (isClientDisconnected()) {
                logger.info(`Search cancelled after ${i} of ${textFiles.length} files: "${query}"`);
                return;
            }

            const fileKey = textFiles[i];
            const fileName = path.basename(fileKey);

            try {
                logger.debug(`[${i + 1}/${textFiles.length}] Searching: ${fileKey}`);

                // Send progress update
                res.write(`data: ${JSON.stringify({ 
                    type: 'progress', 
                    currentFile: fileName,
                    currentPath: fileKey,
                    index: i + 1,
                    total: textFiles.length
                })}\n\n`);

                const isVideo = fileKey.toLowerCase().endsWith('.mp4');
                const content = isVideo ? fileName : await getFileContent(fileKey);

                if (!isVideo && content.toLowerCase().includes(searchTerm)) {
                    // Found a match
                    logger.success(`MATCH FOUND: ${fileKey}`);
                    const preview = isVideo
                        ? `Video filename match: ${fileName}`
                        : extractPreview(content, searchTerm, 300);
                    const mp4Key = await findMatchingMp4(fileKey);

                    const match = {
                        title: fileName,
                        key: fileKey,
                        preview: preview,
                        textFileUrl: getPresignedUrl(fileKey),
                        mp4Url: mp4Key ? getPresignedUrl(mp4Key) : null
                    };

                    if (mp4Key) {
                        logger.info(`  ↳ Linked MP4: ${path.basename(mp4Key)}`);
                    }

                    results.push(match);

                    // Send result event
                    res.write(`data: ${JSON.stringify({ type: 'match', result: match })}\n\n`);
                }
            } catch (error) {
                logger.warn(`Error processing file ${fileKey}`, error.message);
                // Send error event but continue
                res.write(`data: ${JSON.stringify({ type: 'fileError', file: fileKey, error: error.message })}\n\n`);
            }
        }

        const duration = ((Date.now() - startTime) / 1000).toFixed(2);
        logger.success(`✅ SEARCH COMPLETE: Found ${results.length} matches in ${duration}s`);

        // Send completion event
        res.write(`data: ${JSON.stringify({ 
            type: 'complete',
            resultCount: results.length,
            results: results.sort((a, b) => a.title.localeCompare(b.title)),
            duration: duration
        })}\n\n`);

        res.end();

    } catch (error) {
        logger.error('Search error', error.message);
        res.write(`data: ${JSON.stringify({ type: 'error', message: error.message })}\n\n`);
        res.end();
    }
}

/**
 * Extract preview text around search term
 */
function extractPreview(text, searchTerm, maxLength) {
    const lowerText = text.toLowerCase();
    const index = lowerText.indexOf(searchTerm);

    if (index === -1) {
        return text.substring(0, maxLength);
    }

    const start = Math.max(0, index - 100);
    const end = Math.min(text.length, index + searchTerm.length + 200);

    let preview = text.substring(start, end);

    if (start > 0) preview = '...' + preview;
    if (end < text.length) preview = preview + '...';

    return preview;
}

/**
 * Health check endpoint
 */
app.get('/api/health', (req, res) => {
    logger.debug('Health check requested');
    res.json({ status: 'ok', message: 'Shorts search server is running' });
});

/**
 * Root endpoint
 */
app.get('/', (req, res) => {
    logger.debug('Serving index.html');
    res.sendFile(path.join(__dirname, 'index.html'));
});

// Start server
app.listen(PORT, () => {
    logger.success(`Server started on port ${PORT}`);
    console.log(`
╔══════════════════════════════════════════╗
║     Shorts Search Server Running          ║
╠══════════════════════════════════════════╣
║  URL: http://localhost:${PORT}                ║
║  S3 Bucket: ${BUCKET}         ║
║  Profile: ${process.env.AWS_PROFILE || 'dropbox-sync'}                        ║
║  Logging: ENABLED                        ║
║  Log File: ${logFilePath}  ║
╚══════════════════════════════════════════╝
    `);
    logger.info(`Log file: ${logFilePath}`);
});

// Graceful shutdown
process.on('SIGINT', () => {
    logger.info('Shutting down...');
    process.exit(0);
});
