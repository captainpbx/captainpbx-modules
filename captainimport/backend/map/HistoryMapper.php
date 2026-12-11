<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

use CaptainPbx\Modules\CaptainImport\Source\SqlDumpReader;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class HistoryMapper
{
    /** Column order of a cdr dump that has VALUES and no column list. */
    private const CDR_COLUMNS = [
        'calldate', 'clid', 'src', 'dst', 'dcontext', 'channel', 'dstchannel', 'lastapp', 'lastdata',
        'duration', 'billsec', 'disposition', 'amaflags', 'accountcode', 'uniqueid', 'userfield',
        'did', 'recordingfile', 'cnum', 'cnam', 'outbound_cnum', 'outbound_cnam', 'dst_cnam',
        'linkedid', 'peeraccount', 'sequence',
    ];

    public function __construct(
        private readonly SqlDumpReader $sql,
    ) {
    }

    /**
     * @param array{
     *   timezone?: string,
     *   from?: string,
     *   to?: string,
     *   mailboxes?: list<string>,
     *   trunks?: list<array{name: string, id: string}>,
     *   patterns?: list<string>,
     *   desks?: list<string>
     * } $options
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(string $root, string $stepKey, array $options = []): array
    {
        $items = [];
        if ($stepKey === 'voicemail_messages') {
            $items = $this->voicemail($root, $options);
        } elseif ($stepKey === 'history') {
            $items = $this->history($root, $options);
        }
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            $key = (string) ($item['natural_key'] ?? '');
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function voicemail(string $root, array $options): array
    {
        $boxes = $this->set($options['mailboxes'] ?? []);
        $tz = (string) ($options['timezone'] ?? 'UTC');
        $from = (string) ($options['from'] ?? '');
        $to = (string) ($options['to'] ?? '');
        $out = [];
        foreach ($this->roots($root) as $scan) {
        foreach ($this->files($scan) as $path) {
            $rel = $this->rel($scan, $path);
            if (!str_contains($rel, '/voicemail/')) {
                continue;
            }
            $parts = explode('/', $rel);
            $at = array_search('voicemail', $parts, true);
            if ($at === false || !isset($parts[$at + 2])) {
                continue;
            }
            $box = $parts[$at + 2];
            $rest = array_slice($parts, $at + 3);
            if ($rest === []) {
                continue;
            }
            $known = $boxes === [] || isset($boxes[$box]);
            $base = $rest[0];
            if (count($rest) === 1 && $this->greetingSlot($base) !== null) {
                $slot = (string) $this->greetingSlot($base);
                $out[] = $this->item('vm_greeting', 'vmgreet:' . $box . ':' . $slot, [
                    'source_id' => 'vmgreet:' . $box . ':' . $slot,
                    'mailbox' => $box,
                    'extension_ref' => 'number:' . $box,
                    'slot' => $slot,
                    'audio_path' => $path,
                    'bytes' => (int) (@filesize($path) ?: 0),
                ], $known ? 'new' : 'skip', $known ? [] : [$this->issue('blocker', 'mailbox_not_imported', 'mailbox', ['mailbox' => $box])]);
                continue;
            }
            if (count($rest) < 2 || !str_ends_with(strtolower($base = $rest[count($rest) - 1]), '.txt')) {
                continue;
            }
            $folderName = $rest[0];
            $msg = pathinfo($base, PATHINFO_FILENAME);
            $meta = $this->messageMeta(dirname($path) . '/' . $base);
            $received = $this->toUtc((string) ($meta['origtime'] !== '' ? $meta['origtime'] : $meta['origdate']), $tz);
            if (!$this->inRange($received, $from, $to)) {
                continue;
            }
            [$folder, $info] = $this->folder($folderName);
            $audio = $this->audioBeside(dirname($path), $msg);
            $issues = $info;
            $status = 'new';
            if (!$known) {
                $status = 'skip';
                $issues[] = $this->issue('blocker', 'mailbox_not_imported', 'mailbox', ['mailbox' => $box]);
            }
            if ($audio === null) {
                $status = 'skip';
                $issues[] = $this->issue('blocker', 'audio_missing', 'audio', []);
            }
            $key = 'vmmsg:' . $box . ':' . $folderName . ':' . $msg;
            $out[] = $this->item('vm_message', $key, [
                'source_id' => $key,
                'kind' => 'vm_message',
                'mailbox' => $box,
                'extension_ref' => 'number:' . $box,
                'caller_id' => $meta['caller_id'],
                'caller_name' => $meta['caller_name'],
                'duration_ms' => $meta['duration'] * 1000,
                'folder' => $folder,
                'read_at' => $folder === 'read' ? $received : '',
                'received_at' => $received,
                'audio_path' => $audio ?? '',
                'bytes' => $audio !== null ? (int) (@filesize($audio) ?: 0) : 0,
                'asterisk_msg' => $msg,
                'email_status' => 'imported',
                'transcript_status' => 'none',
            ], $status, $issues);
        }
        }

        return $out;
    }

    /**
     * Call recordings, all of them. Calls themselves are not listed here: years of history are millions of rows,
     * so they are read once from the dump when the import is written (see streamCalls) and only the chosen range,
     * plus every call that has a recording, is copied.
     *
     * @param array<string, mixed> $options
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    private function history(string $root, array $options): array
    {
        $tz = (string) ($options['timezone'] ?? 'UTC');
        $recordings = [];
        foreach ($this->recordingFiles($root) as $path) {
            $name = basename($path);
            $uid = $this->uniqueidFromName($name);
            $keyUid = $uid !== '' ? $uid : pathinfo($name, PATHINFO_FILENAME);
            $key = 'rec:' . $keyUid;
            $start = $this->stampFromName($name, $tz);
            if ($start === '') {
                $mtime = @filemtime($path);
                $start = $mtime !== false ? gmdate('Y-m-d H:i:s', $mtime) : '';
            }
            $recordings[] = $this->item('recording_item', $key, [
                'source_id' => $key,
                'kind' => 'recording_item',
                'uniqueid' => $keyUid,
                'linkedid' => $keyUid,
                'cdr_uniqueid' => $uid,
                'file_name' => $name,
                'sequence' => 0,
                'audio_path' => $path,
                'bytes' => (int) (@filesize($path) ?: 0),
                'start_at' => $start,
                'received_at' => $start,
                'legal_hold' => false,
                'transcript_status' => 'none',
            ], 'new', []);
        }

        return $recordings;
    }

    /**
     * Read the call log once, as a stream, and hand over calls in batches. Legs are folded into calls with a moving
     * window so memory stays flat however large the dump is. A call is kept when it starts on or after $cutoff
     * (empty = everything) or when it has a recording, so every recording can be played from the call report.
     *
     * @param array{timezone?: string, cutoff?: string, desks?: list<string>, trunks?: list<array{name: string, id: string}>, patterns?: list<string>, batch?: int} $options
     * @param callable(list<array<string, mixed>>): void $emit
     * @return array{read: int, kept: int, with_recording: int, links: array<string, string>}
     */
    public function streamCalls(string $root, array $options, callable $emit): array
    {
        $tz = (string) ($options['timezone'] ?? 'UTC');
        $cutoff = trim((string) ($options['cutoff'] ?? ''));
        $desks = $this->set($options['desks'] ?? []);
        $trunks = is_array($options['trunks'] ?? null) ? $options['trunks'] : [];
        $patterns = is_array($options['patterns'] ?? null) ? $options['patterns'] : [];
        $size = max(100, (int) ($options['batch'] ?? 1000));
        $files = [];
        $uids = [];
        foreach ($this->recordingFiles($root) as $path) {
            $name = basename($path);
            $files[$name] = true;
            $uid = $this->uniqueidFromName($name);
            if ($uid !== '') {
                $uids[$uid] = true;
            }
        }
        $stats = ['read' => 0, 'kept' => 0, 'with_recording' => 0, 'links' => []];
        $batch = [];
        $groups = [];
        $latest = [];
        $high = 0;
        $flush = function (bool $all) use (&$groups, &$latest, &$high, &$batch, &$stats, $emit, $size, $cutoff, $files, $uids, $desks, $trunks, $patterns): void {
            foreach (array_keys($groups) as $linked) {
                if (!$all && $latest[$linked] >= $high - 6 * 3600) {
                    continue;
                }
                $legs = $groups[$linked];
                unset($groups[$linked], $latest[$linked]);
                $recorded = false;
                foreach ($legs as $leg) {
                    $file = basename(trim((string) ($leg['recordingfile'] ?? '')));
                    $uid = trim((string) ($leg['uniqueid'] ?? ''));
                    if (($file !== '' && isset($files[$file])) || ($uid !== '' && isset($uids[$uid]))) {
                        $recorded = true;
                        if ($file !== '' && isset($files[$file])) {
                            $stats['links']['file:' . $file] = (string) $linked;
                        }
                        if ($uid !== '' && isset($uids[$uid])) {
                            $stats['links']['uid:' . $uid] = (string) $linked;
                        }
                    }
                }
                $call = $this->foldGroup((string) $linked, $legs);
                if (!$recorded && $cutoff !== '' && substr((string) $call['calldate'], 0, 10) < $cutoff) {
                    continue;
                }
                $item = $this->cdrItem($call, 'UTC', '', '', $desks, $trunks, $patterns);
                if ($item === null) {
                    continue;
                }
                $batch[] = $item['payload'];
                $stats['kept']++;
                $stats['with_recording'] += $recorded ? 1 : 0;
                if (count($batch) >= $size) {
                    $emit($batch);
                    $batch = [];
                }
            }
        };
        foreach ($this->roots($root) as $scan) {
            foreach ($this->cdrFiles($scan) as $path) {
                foreach ($this->sql->rows($path, 'cdr') as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $row = $this->namedCdr($row);
                    $uniqueid = trim((string) ($row['uniqueid'] ?? ''));
                    if ($uniqueid === '') {
                        continue;
                    }
                    $linked = trim((string) ($row['linkedid'] ?? '')) ?: $uniqueid;
                    $start = $this->toUtc((string) ($row['calldate'] ?? ''), $tz);
                    $row['calldate'] = $start;
                    $ts = $start !== '' ? (int) strtotime($start . ' UTC') : 0;
                    $groups[$linked][] = $row;
                    $latest[$linked] = max($latest[$linked] ?? 0, $ts);
                    $high = max($high, $ts);
                    $stats['read']++;
                    // Legs of one call sit close together in time; finished calls leave the window.
                    if ($stats['read'] % 5000 === 0 || count($groups) > 50000) {
                        $flush(count($groups) > 50000);
                    }
                }
            }
        }
        $flush(true);
        if ($batch !== []) {
            $emit($batch);
        }

        return $stats;
    }

    /** @return list<string> */
    private function recordingFiles(string $root): array
    {
        $out = [];
        foreach ($this->roots($root) as $scan) {
            foreach ($this->files($scan) as $path) {
                if (!str_contains($this->rel($scan, $path), '/monitor/')) {
                    continue;
                }
                if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['wav', 'mp3', 'gsm'], true)) {
                    $out[] = $path;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $desks
     * @param list<array<string, mixed>> $trunks
     * @param list<mixed> $patterns
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}|null
     */
    private function cdrItem(array $row, string $tz, string $from, string $to, array $desks, array $trunks, array $patterns): ?array
    {
        $row = $this->namedCdr($row);
        $uniqueid = trim((string) ($row['uniqueid'] ?? ''));
        if ($uniqueid === '') {
            return null;
        }
        $linkedid = trim((string) ($row['linkedid'] ?? ''));
        if ($linkedid === '') {
            $linkedid = $uniqueid;
        }
        $start = $this->toUtc((string) ($row['calldate'] ?? ''), $tz);
        if (!$this->inRange($start, $from, $to)) {
            return null;
        }
        $duration = (int) ($row['duration'] ?? 0);
        $billsec = (int) ($row['billsec'] ?? 0);
        $src = trim((string) ($row['cnum'] ?? ''));
        if ($src === '') {
            $src = trim((string) ($row['src'] ?? ''));
        }
        $dst = trim((string) ($row['dst'] ?? ''));
        $original = trim((string) ($row['original_dst'] ?? ''));
        if ($original === '') {
            $original = $dst;
        }
        $startTs = $start !== '' ? strtotime($start . ' UTC') : false;
        $answer = '';
        $end = '';
        if ($startTs !== false) {
            $end = gmdate('Y-m-d H:i:s', $startTs + max(0, $duration));
            $ring = max(0, $duration - $billsec);
            $answer = $billsec > 0 ? gmdate('Y-m-d H:i:s', $startTs + $ring) : '';
        }
        $channel = (string) ($row['channel'] ?? '');
        $dstChannel = (string) ($row['dstchannel'] ?? '');
        $heard = trim((string) ($row['all_channels'] ?? ''));
        if ($heard === '') {
            $heard = $channel . ' ' . $dstChannel;
        }
        $trunk = $this->trunk($heard, $trunks);
        $direction = $this->direction(
            $src,
            $dst,
            strtolower((string) ($row['dcontext'] ?? '')),
            trim((string) ($row['did'] ?? '')),
            $dstChannel,
            $desks,
            $patterns,
            $trunk !== null,
        );
        $key = 'cdr:' . $linkedid;
        $disp = strtoupper(trim((string) ($row['disposition'] ?? '')));
        if (!in_array($disp, ['ANSWERED', 'NO ANSWER', 'BUSY', 'FAILED', 'CONGESTION'], true)) {
            $disp = 'FAILED';
        }

        return $this->item('cdr_record', $key, [
            'source_id' => $key,
            'kind' => 'cdr_record',
            'uniqueid' => $uniqueid,
            'linkedid' => $linkedid,
            'sequence' => 0,
            'source' => $src,
            'destination' => $dst,
            'original_destination' => $original,
            'start_at' => $start,
            'answer_at' => $answer,
            'end_at' => $end,
            'duration' => $duration,
            'billsec' => $billsec,
            'disposition' => $disp,
            'direction' => $direction,
            'did' => trim((string) ($row['did'] ?? '')),
            'trunk_ref' => $trunk['ref'] ?? '',
            'trunk_name' => $trunk['name'] ?? '',
            'orig_channel' => $channel,
            'recordingfile' => basename((string) ($row['recordingfile'] ?? '')),
            'mos' => '',
        ], 'new', []);
    }

    /**
     * One call per linkedid. Earliest start, latest end, answered if any leg answered,
     * source from the first leg, destination from the leg that answered, trunk from any leg.
     *
     * @param list<array<string, mixed>> $legs
     * @return array<string, mixed>
     */
    private function foldGroup(string $linked, array $legs): array
    {
        usort($legs, function (array $a, array $b): int {
            $start = strcmp((string) ($a['calldate'] ?? ''), (string) ($b['calldate'] ?? ''));
            if ($start !== 0) {
                return $start;
            }

            return ((int) ($a['sequence'] ?? 0)) <=> ((int) ($b['sequence'] ?? 0));
        });
        $first = $legs[0];
        $answered = null;
        $startAt = '';
        $endAt = 0;
        $answerAt = 0;
        $did = '';
        $names = [];
        $heard = '';
        foreach ($legs as $leg) {
            $stamp = (string) ($leg['calldate'] ?? '');
            $begin = $stamp !== '' ? strtotime($stamp . ' UTC') : false;
            $duration = (int) ($leg['duration'] ?? 0);
            $bill = (int) ($leg['billsec'] ?? 0);
            if ($begin !== false) {
                if ($startAt === '' || $stamp < $startAt) {
                    $startAt = $stamp;
                }
                $endAt = max($endAt, $begin + max(0, $duration));
            }
            $isAnswered = strtoupper(trim((string) ($leg['disposition'] ?? ''))) === 'ANSWERED' || $bill > 0;
            if ($isAnswered && $answered === null) {
                $answered = $leg;
                if ($begin !== false) {
                    $answerAt = $begin + max(0, $duration - $bill);
                }
            }
            $legDid = trim((string) ($leg['did'] ?? ''));
            if ($did === '' && $legDid !== '') {
                $did = $legDid;
            }
            $file = basename(trim((string) ($leg['recordingfile'] ?? '')));
            if ($file !== '' && $file !== '.' && $file !== '..') {
                $names[$file] = true;
            }
            $heard .= ' ' . (string) ($leg['channel'] ?? '') . ' ' . (string) ($leg['dstchannel'] ?? '');
        }
        $src = trim((string) ($first['cnum'] ?? ''));
        if ($src === '') {
            $src = trim((string) ($first['src'] ?? ''));
        }
        $dstLeg = $answered ?? $first;
        $dst = trim((string) ($dstLeg['dst'] ?? ''));
        $begin = $startAt !== '' ? strtotime($startAt . ' UTC') : false;
        $duration = $begin !== false && $endAt > 0 ? max(0, $endAt - $begin) : 0;
        $billsec = 0;
        if ($answered !== null && $begin !== false && $answerAt > 0) {
            $billsec = max(0, $endAt - $answerAt);
        }
        $uniqueid = trim((string) ($first['uniqueid'] ?? ''));
        foreach ($legs as $leg) {
            if (trim((string) ($leg['uniqueid'] ?? '')) === $linked) {
                $uniqueid = $linked;
                break;
            }
        }
        return [
            'uniqueid' => $uniqueid,
            'linkedid' => $linked,
            'sequence' => 0,
            'src' => $src,
            'cnum' => $src,
            'dst' => $dst,
            'original_dst' => trim((string) ($first['dst'] ?? '')),
            'dcontext' => (string) ($first['dcontext'] ?? ''),
            'channel' => (string) ($first['channel'] ?? ''),
            'dstchannel' => trim($heard),
            'all_channels' => trim($heard),
            'calldate' => $startAt,
            'duration' => $duration,
            'billsec' => $billsec,
            'disposition' => $answered !== null ? 'ANSWERED' : (string) ($first['disposition'] ?? ''),
            'did' => $did,
            'recordingfile' => $names === [] ? '' : (string) array_key_first($names),
            'recording_names' => array_keys($names),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function namedCdr(array $row): array
    {
        if (isset($row['uniqueid']) || !isset($row['c0'])) {
            return $row;
        }
        if (count($row) !== count(self::CDR_COLUMNS)) {
            return $row;
        }
        $named = $row;
        foreach (self::CDR_COLUMNS as $i => $name) {
            $named[$name] = $row['c' . $i] ?? '';
        }

        return $named;
    }

    /**
     * @param array<string, true> $desks
     * @param list<mixed> $patterns
     */
    private function direction(
        string $src,
        string $dst,
        string $context,
        string $did,
        string $dstChannel,
        array $desks,
        array $patterns,
        bool $trunk,
    ): string {
        $srcDesk = isset($desks[$src]);
        $dstDesk = isset($desks[$dst]);
        if ($srcDesk && $dstDesk) {
            return 'internal';
        }
        $inboundCtx = str_contains($context, 'from-trunk')
            || str_contains($context, 'from-pstn')
            || str_contains($context, 'ext-did')
            || $did !== '';
        if ($inboundCtx && !$srcDesk) {
            return 'inbound';
        }
        $outbound = str_contains($context, 'from-internal') && ($trunk || $this->matchesPattern($dst, $patterns) || str_contains($dstChannel, 'PJSIP/') || str_contains($dstChannel, 'SIP/'));
        if ($outbound && !$dstDesk) {
            return 'outbound';
        }
        if ($dstDesk && !$srcDesk) {
            return 'inbound';
        }
        if ($srcDesk && !$dstDesk) {
            return 'outbound';
        }

        return 'unknown';
    }

    /**
     * @param list<mixed> $patterns
     */
    private function matchesPattern(string $number, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $raw = trim((string) $pattern);
            if ($raw === '') {
                continue;
            }
            $regex = '/^' . str_replace(
                ['N', 'X', 'Z', '.', '+'],
                ['[2-9]', '[0-9]', '[1-9]', '[0-9]+', '\\+'],
                $raw,
            ) . '$/';
            if (@preg_match($regex, $number) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $trunks
     * @return array{name: string, ref: string}|null
     */
    private function trunk(string $channel, array $trunks): ?array
    {
        if (preg_match_all('#(?:PJSIP|SIP)/([^-/\s]+)-#', $channel, $matches) < 1) {
            return null;
        }
        $names = $matches[1];
        foreach ($names as $name) {
            foreach ($trunks as $trunk) {
                if (strcasecmp((string) ($trunk['name'] ?? ''), $name) === 0) {
                    $id = trim((string) ($trunk['id'] ?? ''));

                    return ['name' => $name, 'ref' => $id !== '' ? 'trunk:' . $id : ''];
                }
            }
        }

        return ['name' => (string) $names[0], 'ref' => ''];
    }

    /**
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function folder(string $name): array
    {
        $key = strtolower($name);
        if ($key === 'inbox') {
            return ['new', []];
        }
        if ($key === 'old') {
            return ['read', []];
        }
        if ($key === 'urgent') {
            return ['urgent', []];
        }

        return ['saved', [$this->issue('info', 'custom_folder', 'folder', ['folder' => $name])]];
    }

    private function greetingSlot(string $filename): ?string
    {
        $base = strtolower(pathinfo($filename, PATHINFO_FILENAME));
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['wav', 'gsm'], true)) {
            return null;
        }

        return match ($base) {
            'unavail' => 'unavailable',
            'busy' => 'busy',
            'greet' => 'name',
            'temp' => 'temporary',
            default => null,
        };
    }

    private function audioBeside(string $dir, string $msg): ?string
    {
        foreach ([$msg . '.wav', $msg . '.WAV', $msg . '.gsm'] as $name) {
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array{caller_id: string, caller_name: string, duration: int, origtime: string, origdate: string}
     */
    private function messageMeta(string $path): array
    {
        $text = (string) @file_get_contents($path);
        $caller = '';
        $name = '';
        if (preg_match('/callerid=(?:"([^"]*)")?\s*<?([^>\s]*)>?/i', $text, $match) === 1) {
            $name = trim($match[1] ?? '');
            $caller = trim($match[2] ?? '');
        }
        $origtime = '';
        $origdate = '';
        $duration = 0;
        if (preg_match('/^origtime=(\d+)/m', $text, $match) === 1) {
            $origtime = $match[1];
        }
        if (preg_match('/^origdate=(.+)$/m', $text, $match) === 1) {
            $origdate = trim($match[1]);
        }
        if (preg_match('/^duration=(\d+)/m', $text, $match) === 1) {
            $duration = (int) $match[1];
        }

        return [
            'caller_id' => substr($caller, 0, 64),
            'caller_name' => substr($name, 0, 128),
            'duration' => $duration,
            'origtime' => $origtime,
            'origdate' => $origdate,
        ];
    }

    private function uniqueidFromName(string $name): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $parts = explode('-', $base);
        if (count($parts) < 6) {
            return '';
        }

        return implode('-', array_slice($parts, 5));
    }

    private function stampFromName(string $name, string $tz): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        if (preg_match('/-(\d{8})-(\d{6})-/', $base, $match) !== 1) {
            return '';
        }

        return $this->toUtc($match[1] . ' ' . substr($match[2], 0, 2) . ':' . substr($match[2], 2, 2) . ':' . substr($match[2], 4, 2), $tz);
    }

    private function toUtc(string $raw, string $tz): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (ctype_digit($raw)) {
            return gmdate('Y-m-d H:i:s', (int) $raw);
        }
        try {
            $zone = new DateTimeZone($tz !== '' ? $tz : 'UTC');
        } catch (\Throwable) {
            $zone = new DateTimeZone('UTC');
        }
        try {
            $stamp = new DateTimeImmutable($raw, $zone);
        } catch (\Throwable) {
            return '';
        }

        return $stamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function inRange(string $stamp, string $from, string $to): bool
    {
        if ($stamp === '') {
            return $from === '' && $to === '';
        }
        $day = substr($stamp, 0, 10);
        if ($from !== '' && $day < $from) {
            return false;
        }
        if ($to !== '' && $day > $to) {
            return false;
        }

        return true;
    }

    /**
     * @param list<mixed> $values
     * @return array<string, true>
     */
    private function set(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            $text = trim((string) $value);
            if ($text !== '') {
                $out[$text] = true;
            }
        }

        return $out;
    }

    /**
     * The staged history folder, plus a sibling pull/ from an SSH copy.
     *
     * @return list<string>
     */
    private function roots(string $root): array
    {
        $roots = [];
        if (is_dir($root)) {
            $roots[] = $root;
        }
        $pull = dirname($root) . '/pull';
        if ($pull !== $root && is_dir($pull)) {
            $roots[] = $pull;
        }
        if ($roots === []) {
            $roots[] = $root;
        }

        return $roots;
    }

    /** @return list<string> */
    private function files(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $out[] = $file->getPathname();
            }
        }
        sort($out);

        return $out;
    }

    /** @return list<string> */
    private function cdrFiles(string $root): array
    {
        $out = [];
        foreach ($this->files($root) as $path) {
            $name = strtolower(basename($path));
            if ($name === 'cdr.sql' || $name === 'cdr.sql.gz') {
                $out[] = $path;
            }
        }

        return $out;
    }

    private function rel(string $root, string $path): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function issue(string $severity, string $code, string $field, array $params): array
    {
        return [
            'severity' => $severity,
            'code' => $code,
            'field' => $field,
            'message_params' => $params,
            'suggestion' => null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $kind, string $key, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => $kind,
            'natural_key' => $key,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
