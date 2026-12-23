<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * JS8Net exposes unpacked text and JS8Call first/last/data bits, not the
 * original varicode frame class or a checksum-validated directed envelope.
 * Assemble bounded observations only; never authorize a response or storage.
 */
final class CM_FIDO_JS8Net_Receive
{
    private array $buffers = [];
    private array $seen = [];
    private const LIMIT = 32;
    private const MAX_TEXT = 2048;

    public function clear(): void { $this->buffers = $this->seen = []; }

    public function count(int $now): int
    {
        $this->prune($now);
        return count($this->buffers);
    }

    private function prune(int $now): void
    {
        $this->buffers = array_filter($this->buffers, static fn(array $b): bool => $b['expires'] >= $now);
        $this->seen = array_filter($this->seen, static fn(int $until): bool => $until >= $now);
    }

    /** The decoder reports UTC HHMMSS, not Unix milliseconds. Resolve midnight. */
    public static function slot(mixed $utc, int $now): ?int
    {
        if (!is_int($utc) || $utc < 0 || $utc > 235959) { return null; }
        $h = intdiv($utc, 10000); $m = intdiv($utc % 10000, 100); $s = $utc % 100;
        if ($h > 23 || $m > 59 || $s > 59) { return null; }
        $day = $now - ($now % 86400);
        $at = $day + 3600 * $h + 60 * $m + $s;
        if ($at > $now + 43200) { $at -= 86400; }
        if ($at < $now - 43200) { $at += 86400; }
        // Permit slow-mode decoder latency but never process replayed history.
        return $at <= $now + 5 && $at >= $now - 90 ? $at : null;
    }

    public static function frame(array $event, ?int $dial, int $now): ?array
    {
        $data = $event['data'] ?? null;
        $bits = $event['frame_type'] ?? null;
        $mode = $event['mode'] ?? null;
        $offset = $event['frequency'] ?? null;
        if (!is_string($data) || $data === '' || strlen($data) > 512 || !preg_match('//u', $data)
            || preg_match('/\p{C}/u', $data) || !is_int($bits) || $bits < 0 || $bits > 7
            || !in_array($mode, [0,1,2,4,8], true) || (!is_float($offset) && !is_int($offset))
            || !is_finite((float)$offset) || $offset < 0 || $offset > 10000) { return null; }
        $offset = (int)round($offset);
        $params = ['BITS'=>$bits,'SPEED'=>$mode,'OFFSET'=>$offset];
        if ($dial !== null && $dial > 0) { $params['DIAL']=$dial; $params['FREQ']=$dial+$offset; }
        $snr=$event['snr'] ?? null;
        if (is_int($snr) && $snr >= -99 && $snr <= 99) { $params['SNR']=$snr; }
        $slot = self::slot($event['utc'] ?? null, $now);
        if ($slot !== null) { $params['UTC']=$slot*1000; }
        return ['type'=>'RX.ACTIVITY','value'=>$data,'params'=>$params];
    }

    /** Header grammar of the bridge's unpacked heartbeat and directed strings.
     * Even a matching data frame is only a possible header, not proof of identity.
     */
    private static function header(string $text): ?array
    {
        if (!preg_match('~\A\s*([A-Z0-9/]+):?\s+([A-Z0-9/@]+)(?:\s+(.*))?\z~uD', $text, $m)
            || !CM_FIDO_JS8_Received::hearingCall($m[1])
            || !(CM_FIDO_JS8_Received::hearingCall($m[2]) || CM_FIDO_JS8_Groups::validAddress($m[2]))) { return null; }
        return [$m[1],$m[2],$m[3] ?? ''];
    }

    public function push(array $frame, int $now): ?array
    {
        $this->prune($now);
        $p=$frame['params']; $text=$frame['value'];
        $bits=$p['BITS']; $first=($bits & 1)!==0; $last=($bits & 2)!==0;
        if (!isset($p['UTC'])) { return null; }
        $slot=intdiv($p['UTC'],1000);
        $channel=($p['DIAL'] ?? 0).':'.$p['SPEED'].':';
        $key=$channel.$p['OFFSET'];
        $hash=hash('sha256',$key.':'.$slot.':'.$bits.':'.$text);
        if (isset($this->seen[$hash])) { return null; }
        if (count($this->seen)>=512) { array_shift($this->seen); }
        $this->seen[$hash]=$now+120;
        $near=[];
        for ($delta=-2;$delta<=2;++$delta) {
            $k=$channel.($p['OFFSET']+$delta);
            if (isset($this->buffers[$k])) { $near[]=$k; }
        }
        $duration=CM_FIDO_JS8_RX_Protection::seconds($p['SPEED']);
        if ($first) {
            // A competing first frame on the same channel invalidates old assembly.
            foreach ($near as $k) { unset($this->buffers[$k]); }
            $header=($bits & 4)===0 ? self::header(trim($text)) : null;
            if ($header===null) { return null; }
            $b=['from'=>$header[0],'to'=>$header[1],'body'=>$header[2], 'params'=>$p,'slot'=>$slot,'expires'=>$now+2*$duration+5,'continued'=>false];
            if (!$last) {
                if (count($this->buffers)>=self::LIMIT) { array_shift($this->buffers); }
                $this->buffers[$key]=$b;
                return null;
            }
        } else {
            if (count($near)!==1) {
                foreach ($near as $k) { unset($this->buffers[$k]); }
                return null;
            }
            $k=$near[0]; $b=$this->buffers[$k]; unset($this->buffers[$k]);
            // Missing slots, competing same-slot decodes, late or reordered fragments
            // cannot produce a completed observation. Do not invent missing text.
            if (abs(($slot-$b['slot'])-$duration)>2 || strlen($b['body'].$text)>self::MAX_TEXT) { return null; }
            $b['body'].=(!$b['continued'] && $b['body']!=='' ? ' ' : '').$text; $b['continued']=true; $b['slot']=$slot; $b['expires']=$now+2*$duration+5;
            if (!$last) { $this->buffers[$k]=$b; return null; }
        }
        $body=trim($b['body']);
        if ($body==='' || strlen($body)>self::MAX_TEXT || str_contains($body,'..')) { return null; }
        $params=$b['params']+['FROM'=>$b['from'],'TO'=>$b['to']];
        $params['TEXT']=$b['to'].' '.$body;
        // Only passive parsers see this normalized observation. No artificial EOT
        // or checksum status is supplied to application message parsers.
        $params['CMD']='';
        if (preg_match('/\A(HEARTBEAT SNR|HEARTBEAT|GRID|HEARING|SNR|POST|MSG TO:|MSG|ACK)(?:\s|$)/D',$body,$m)) {
            $params['CMD']=$m[1];
        }
        if ($params['CMD']==='HEARTBEAT' && $b['to']==='@HB'
            && preg_match('/\AHEARTBEAT ([A-R]{2}[0-9]{2}(?:[A-X]{2})?)(?:\s|$)/D',$body,$m)) { $params['GRID']=$m[1]; }
        return ['type'=>'RX.DIRECTED','value'=>$b['from'].': '.$params['TEXT'],'params'=>$params,'observation_only'=>true];
    }
}
