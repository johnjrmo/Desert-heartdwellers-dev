const fs = require('fs');
const AWS = require('aws-sdk');

async function main() {
    const snapshot = JSON.parse(fs.readFileSync(`${process.env.HOME}/Library/Application Support/VideoScheduler/youtube-batch.json`, 'utf8'));
    const s3 = new AWS.S3({ region: 'us-east-1', credentials: new AWS.SharedIniFileCredentials({ profile: 'dropbox-sync' }) });
    const bucket = 'desert-heartdwellers';
    const prefix = 'come-pray-with-me/';
    const records = snapshot.items.filter(item => item.state === 'completed');
    let matched = 0;
    let updated = 0;
    let continuation;
    do {
        const page = await s3.listObjectsV2({ Bucket: bucket, Prefix: prefix, ...(continuation ? { ContinuationToken: continuation } : {}) }).promise();
        for (const object of page.Contents || []) {
            const matches = records.filter(item => prefix + item.fileName === object.Key);
            if (matches.length !== 1) continue;
            const item = matches[0];
            if (!/^[A-Za-z0-9_-]{11}$/.test(item.videoID) || !Number.isSafeInteger(item.startSeconds) || item.startSeconds < 0) continue;
            matched++;
            if (!process.argv.includes('--apply')) continue;
            const original = await s3.getObject({ Bucket: bucket, Key: object.Key, IfMatch: object.ETag }).promise();
            if (original.Metadata && original.Metadata['youtube-video-id']) continue;
            await s3.putObject({ Bucket: bucket, Key: object.Key, Body: original.Body,
                ContentType: original.ContentType || 'text/plain; charset=utf-8',
                Metadata: { ...original.Metadata, 'youtube-video-id': item.videoID, 'youtube-start-seconds': String(item.startSeconds) }
            }).promise();
            updated++;
        }
        continuation = page.IsTruncated ? page.NextContinuationToken : undefined;
        if (page.IsTruncated && !continuation) throw new Error('Incomplete listing');
    } while (continuation);
    console.log(JSON.stringify({ matched, updated, applied: process.argv.includes('--apply') }));
}

main().catch(error => { console.error(error.code || error.message); process.exitCode = 1; });