<?php
/**
 * Fetch BHL OCR page text for every row in textpages.csv into a local cache.
 *
 *   textpages.csv columns: BarCode, ItemID, PageID, SequenceOrder, url
 *   url is a stub appended to OCR_BASE to form the S3 object URL.
 *   text is stored at cache/{BarCode}/{SequenceOrder:0000}.txt
 *
 * Parallel (curl_multi) and re-runnable: files already on disk are skipped,
 * so subsequent runs only fetch what is missing.
 *
 * HTTP status is checked per request before anything is written:
 *   200  -> save the body (a 0-byte body is kept: page exists, no OCR text)
 *   404  -> save a 0-byte marker so the page is not re-fetched next run
 *   else -> save nothing (timeout/5xx/etc are transient; retry next run)
 *
 * Usage: php fetch.php [csv_path]
 *   csv_path defaults to textpages.csv; pass a subset for testing.
 */

// 218k+ rows mean the work list alone can blow past PHP's default 128M.
ini_set('memory_limit', '1024M');

const CSV_PATH       = __DIR__ . '/textpages.csv';
const CACHE_DIR      = __DIR__ . '/cache';
const OCR_BASE       = 'https://bhl-open-data.s3.us-east-2.amazonaws.com/ocr/';
const PARALLEL       = 32;
const PROGRESS_EVERY = 2000;

// ---------- helpers -----------------------------------------------------

function text_path($barcode, $seq) {
    return CACHE_DIR . '/' . $barcode . '/' . sprintf('%04d.txt', $seq);
}

/**
 * Download a batch of jobs in parallel via curl_multi.
 * Each job: ['url' => ..., 'dest' => ...].
 * Returns per-key outcome: 'saved' | 'empty' | 'missing' | error code/int.
 */
function fetch_batch(array $jobs) {
    $mh = curl_multi_init();
    $handles = [];
    $files   = [];
    foreach ($jobs as $key => $job) {
        @mkdir(dirname($job['dest']), 0755, true);
        $tmp = $job['dest'] . '.part';
        $fp  = fopen($tmp, 'wb');
        $ch  = curl_init($job['url']);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_USERAGENT, 'bhl-all-the-text/0.1');
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
        $files[$key]   = ['fp' => $fp, 'tmp' => $tmp, 'dest' => $job['dest']];
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $key => $ch) {
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($files[$key]['fp']);
        $tmp  = $files[$key]['tmp'];
        $dest = $files[$key]['dest'];
        if ($code === 200) {
            // Keep the body, even if empty (page exists but has no OCR text).
            rename($tmp, $dest);
            $results[$key] = filesize($dest) > 0 ? 'saved' : 'empty';
        } elseif ($code === 404) {
            // No OCR object for this page: leave a 0-byte marker so we skip it
            // on the next run instead of re-requesting a known-missing key.
            @unlink($tmp);
            touch($dest);
            $results[$key] = 'missing';
        } else {
            // Transient (timeout=0, 5xx, 403, ...): save nothing so it retries.
            @unlink($tmp);
            $results[$key] = $code;
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}

// ---------- read input --------------------------------------------------

$csv_path = $argv[1] ?? CSV_PATH;
$fh = fopen($csv_path, 'r');
if (!$fh) { fwrite(STDERR, "cannot open $csv_path\n"); exit(1); }
$header = fgetcsv($fh);
$col = array_flip($header);
foreach (['BarCode', 'SequenceOrder', 'url'] as $need) {
    if (!isset($col[$need])) {
        fwrite(STDERR, "missing column '$need' in " . CSV_PATH . "\n");
        exit(1);
    }
}

// ---------- plan work (skip anything already on disk) -------------------

$work = [];
$total = 0;
while (($row = fgetcsv($fh)) !== false) {
    if (count($row) <= $col['url'] || $row[$col['url']] === '') continue;
    $total++;
    $barcode = $row[$col['BarCode']];
    $seq     = (int) $row[$col['SequenceOrder']];
    $dest    = text_path($barcode, $seq);
    if (file_exists($dest)) continue; // resume: already fetched (incl. markers)
    $work[] = ['url' => OCR_BASE . $row[$col['url']], 'dest' => $dest];
}
fclose($fh);

fprintf(STDERR, "%d pages need text (of %d total)\n", count($work), $total);
if (!$work) { fprintf(STDERR, "nothing to do\n"); exit(0); }

// ---------- fetch in parallel batches -----------------------------------

@mkdir(CACHE_DIR, 0755, true);

$done = 0;
$stats = ['saved' => 0, 'empty' => 0, 'missing' => 0, 'error' => 0];
$start_time = time();

foreach (array_chunk($work, PARALLEL) as $batch) {
    $results = fetch_batch($batch);
    foreach ($results as $r) {
        if (is_string($r) && isset($stats[$r])) $stats[$r]++;
        else $stats['error']++;
    }
    $done += count($batch);
    if ($done % PROGRESS_EVERY < PARALLEL) {
        $elapsed = max(1, time() - $start_time);
        $rate = $done / $elapsed;
        $remain = $rate > 0 ? round((count($work) - $done) / $rate) : 0;
        fprintf(
            STDERR,
            "%d/%d  saved=%d empty=%d missing=%d error=%d  %.0f/s  ~%ds left\n",
            $done, count($work),
            $stats['saved'], $stats['empty'], $stats['missing'], $stats['error'],
            $rate, $remain
        );
    }
}

fprintf(
    STDERR,
    "done: %d fetched  saved=%d empty=%d missing=%d error=%d\n",
    $done, $stats['saved'], $stats['empty'], $stats['missing'], $stats['error']
);
// Pages left as 'error' have no file on disk and will be retried on the next run.
