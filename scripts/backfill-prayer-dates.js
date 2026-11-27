const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const AWS = require('aws-sdk');

function filenameDate(key) {
    const match = /(?:^|\s)(\d{2})-(\d{2})-(\d{4}|\d{2})\.txt$/i.exec(key);
    if (!match) return null;
    const month = Number(match[1]);
    const day = Number(match[2]);
    const year = Number(match[3]) + (match[3].length === 2 ? 2000 : 0);
    const date = new Date(Date.UTC(year, month - 1, day));
    if (date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return null;
    return `${year}-${match[1]}-${match[2]}`;
}

async function main() {
    const snapshot = JSON.parse(fs.readFileSync(`${process.env.HOME}/Library/Application Support/VideoScheduler/youtube-batch.json`, 'utf8'));
    const records = snapshot.items.filter(item => item.state === 'completed');
    let dates = [];
    if (!process.argv.includes('--filename-dates')) {
    const parser = fs.readFileSync(path.join(__dirname, '../../video-scheduler/Sources/VideoScheduler/Services/RecordedDate.swift'), 'utf8');
    const result = spawnSync('swift', ['-e', parser + '\nlet titles = try JSONDecoder().decode([String].self, from: FileHandle.standardInput.readDataToEndOfFile())\nlet dates = titles.map { RecordedDate.extract(from: $0) }\nFileHandle.standardOutput.write(try JSONEncoder().encode(dates))'], {
        input: JSON.stringify(records.map(item => item.title)), encoding: 'utf8', maxBuffer: 8 * 1024 * 1024
    });
    if (result.status !== 0) throw new Error(result.stderr || 'Date parsing failed');
    dates = JSON.parse(result.stdout);
    }
    const s3 = new AWS.S3({ region: 'us-east-1', credentials: new AWS.SharedIniFileCredentials({ profile: 'dropbox-sync' }) });
    const bucket = 'desert-heartdwellers';
    const prefix = 'come-pray-with-me/';
    const summary = { scanned: 0, alreadyDated: 0, candidates: 0, updated: 0, skipped: [], applied: process.argv.includes('--apply') };
    let continuation;
    do {
        const page = await s3.listObjectsV2({ Bucket: bucket, Prefix: prefix, Delimiter: '/', ...(continuation ? { ContinuationToken: continuation } : {}) }).promise();
        for (const object of page.Contents || []) {
            if (!object.Key.endsWith('.txt') || !object.Size) continue;
            summary.scanned++;
            const original = await s3.headObject({ Bucket: bucket, Key: object.Key }).promise();
            if (original.Metadata && original.Metadata['recorded-date']) { summary.alreadyDated++; continue; }
            const indexes = records.map((item, index) => prefix + item.fileName === object.Key ? index : -1).filter(index => index >= 0);
            const date = process.argv.includes('--filename-dates') ? filenameDate(object.Key)
                : (indexes.length === 1 ? dates[indexes[0]] : null);
            if (!date) {
                summary.skipped.push({ key: object.Key, reason: indexes.length !== 1 ? 'No unique completed batch title' : 'No unambiguous date in original title' });
                continue;
            }
            summary.candidates++;
            console.log(JSON.stringify({ key: object.Key, recordedDate: date, action: summary.applied ? 'update' : 'preview' }));
            if (!summary.applied) continue;
            const headers = {};
            for (const name of ['ContentType', 'CacheControl', 'ContentDisposition', 'ContentEncoding', 'ContentLanguage', 'Expires', 'WebsiteRedirectLocation', 'ServerSideEncryption', 'SSEKMSKeyId', 'BucketKeyEnabled', 'StorageClass']) {
                if (original[name] !== undefined) headers[name] = original[name];
            }
            await s3.copyObject({ Bucket: bucket, Key: object.Key,
                CopySource: `${bucket}/${object.Key.split('/').map(encodeURIComponent).join('/')}`,
                CopySourceIfMatch: original.ETag,
                MetadataDirective: 'REPLACE',
                Metadata: { ...original.Metadata, 'recorded-date': date }, ...headers
            }).promise();
            const verified = await s3.headObject({ Bucket: bucket, Key: object.Key }).promise();
            if (verified.Metadata['recorded-date'] !== date || verified.ContentLength !== original.ContentLength || verified.ETag !== original.ETag
                || Object.entries(original.Metadata || {}).some(([key, value]) => verified.Metadata[key] !== value)) {
                throw new Error(`Metadata verification failed: ${object.Key}`);
            }
            summary.updated++;
        }
        continuation = page.IsTruncated ? page.NextContinuationToken : undefined;
        if (page.IsTruncated && !continuation) throw new Error('Incomplete listing');
    } while (continuation);
    console.log(JSON.stringify(summary));
}

if (require.main === module) {
    main().catch(error => { console.error(error.code || error.message); process.exitCode = 1; });
}
module.exports = { filenameDate };