<?php
namespace App\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** HTTPS-authenticated external UTC, advanced by monotonic elapsed time only. */
final class InternetAttendanceClock implements AttendanceClock
{
    private const FRESH_SECONDS = 60;
    private const HOLDOVER_SECONDS = 300;
    private const MIN_EPOCH = 1577836800; // 2020-01-01, independent of local clock.
    private const MAX_EPOCH = 4102444800; // 2100-01-01.
    private ?int $epoch = null;
    private ?int $anchor = null;
    private string $provider = 'unavailable';
    private Closure $fetch;
    private Closure $monotonic;
    private bool $shared;
    private bool $allowHoldover;
    private ?int $retryAfter = null;
    // Relay samples have their own signed validity window. Never copy them into
    // the HTTPS sample or give them a new five-minute holdover on failure.
    private ?int $relayEpoch = null;
    private ?int $relayAnchor = null;
    private ?int $relayDeadline = null;
    private string $relayProvider = 'unavailable';
    private ?int $relayRetryAfter = null;
    private bool $usingRelay = false;
    private ?Closure $relayReader;


    public function __construct(?Closure $fetch = null, ?Closure $monotonic = null, ?bool $allowHoldover = null, ?Closure $relayReader = null)
    {
        $this->shared = $fetch === null && $monotonic === null;
        $this->allowHoldover = $allowHoldover ?? $this->shared;
        $this->fetch = $fetch ?? $this->fetchFromInternet(...);
        $this->monotonic = $monotonic ?? static fn(): int => hrtime(true);
        $this->relayReader = $relayReader;
    }

    public function now(): DateTimeImmutable
    {
        $tick = ($this->monotonic)();
        if ($this->usesRelay() && ($this->relayRetryAfter === null || $tick >= $this->relayRetryAfter)) {
            try {
                $now = $this->relayNow();
                $this->relayRetryAfter = null;
                $this->usingRelay = true;
                return $now;
            } catch (RuntimeException $e) {
                // Optional optimization only. A stopped or misconfigured relay must
                // not disable the independently verified HTTPS clock.
                $this->relayEpoch = $this->relayAnchor = $this->relayDeadline = null;
                $this->relayProvider = 'unavailable';
                $this->relayRetryAfter = ($this->monotonic)() + 10000000000;
            }
        }
        $this->usingRelay = false;
        // Preserve the original direct HTTPS validation, cache and bounded
        // holdover. No browser time or new OS wall-clock fallback is introduced.
        return $this->directNow();
    }

    private function usesRelay(): bool
    {
        return $this->relayReader !== null || ($this->shared && AttendanceClockRelay::configured());
    }

    private function directNow(): DateTimeImmutable
    {
        $tick = ($this->monotonic)();
        $elapsed = $this->anchor === null ? -1 : $tick - $this->anchor;
        if ($this->epoch === null || $elapsed < 0 || ($elapsed >= self::FRESH_SECONDS * 1000000000 && ($this->retryAfter===null||$tick>=$this->retryAfter||$elapsed>=self::HOLDOVER_SECONDS*1000000000))) {
            // Only a previously verified monotonic sample may bridge a short outage.
            $previous=[$this->epoch,$this->anchor,$this->provider];
            $this->epoch = null;
            $this->anchor = null;
            $this->provider = 'unavailable';
            $this->retryAfter = null;
            try {
                $sample = $this->shared ? $this->sharedSample() : ($this->fetch)();
                if (!is_array($sample) || !is_int($sample['epoch'] ?? null) || !self::validEpoch($sample['epoch']) || !is_string($sample['source'] ?? null) || $sample['source'] === '') {
                    throw new RuntimeException('Invalid external time sample.');
                }
                $this->epoch = $sample['epoch'];
                $this->anchor = $sample['anchor'] ?? ($this->monotonic)();
                $this->provider = $sample['source'];
                $elapsed = max(0,($this->monotonic)()-$this->anchor);
                if($elapsed>=self::HOLDOVER_SECONDS*1000000000)throw new RuntimeException('External time sample is too old.');
                if(str_contains($this->provider,'holdover'))$this->retryAfter=($this->monotonic)()+10000000000;
            } catch (\Exception $e) {
                [$oldEpoch,$oldAnchor,$oldSource]=$previous;$age=$oldAnchor===null?-1:($this->monotonic)()-$oldAnchor;
                if(!$this->allowHoldover||$oldEpoch===null||$age<0||$age>=self::HOLDOVER_SECONDS*1000000000||!str_contains($oldSource,'HTTPS')){$this->epoch=null;$this->anchor=null;$this->provider='unavailable';throw new RuntimeException('Verified internet time is unavailable. Attendance is paused; retry when the server can reach a trusted HTTPS time source.',0,$e);}
                $this->epoch=$oldEpoch;$this->anchor=$oldAnchor;$this->provider=str_contains($oldSource,'holdover')?$oldSource:$oldSource.' (short holdover)';$elapsed=$age;$this->retryAfter=($this->monotonic)()+10000000000;
            }
        }
        // Use the remote response instant at receipt (slightly conservative for absence marking).
        $seconds = $this->epoch + intdiv($elapsed, 1000000000);
        return (new DateTimeImmutable('@'.$seconds))->setTimezone(new DateTimeZone('UTC'));
    }

    private function relayNow(): DateTimeImmutable
    {
        $tick = ($this->monotonic)();
        if ($this->relayDeadline === null || $tick >= $this->relayDeadline || $tick < $this->relayAnchor) {
            $sample = $this->relayReader !== null ? ($this->relayReader)() : AttendanceClockRelay::read();
            // The production reader authenticates the response and subtracts
            // round-trip time. Keep a defensive validity check at this boundary.
            if (!is_array($sample) || !is_int($sample['epoch'] ?? null) || !self::validEpoch($sample['epoch'])
                || !is_string($sample['source'] ?? null) || !in_array($sample['source'], ['Cloudflare HTTPS','Google HTTPS','Cloudflare HTTPS (short holdover)','Google HTTPS (short holdover)'], true)
                || !is_int($sample['remaining_ms'] ?? null) || $sample['remaining_ms'] <= 0 || $sample['remaining_ms'] > 2000) {
                throw new RuntimeException('Invalid verified relay sample.');
            }
            $this->relayEpoch = $sample['epoch'];
            $this->relayAnchor = ($this->monotonic)();
            $this->relayDeadline = $this->relayAnchor + $sample['remaining_ms'] * 1000000;
            $this->relayProvider = $sample['source'];
        }
        $elapsed = max(0, ($this->monotonic)() - $this->relayAnchor);
        return (new DateTimeImmutable('@'.($this->relayEpoch + intdiv($elapsed, 1000000000))))->setTimezone(new DateTimeZone('UTC'));
    }

    /** Relay process only: propagate the original sample's deadline, never extend holdover. */
    public function relaySample(): array
    {
        if($this->usesRelay())throw new RuntimeException('Clock relay cannot delegate to itself.');
        $now=$this->now();$age=max(0,($this->monotonic)()-$this->anchor);
        $limit=str_contains($this->provider,'HTTPS')?self::HOLDOVER_SECONDS:self::FRESH_SECONDS;
        $remaining=(int)floor(($limit*1000000000-$age)/1000000);
        if($remaining<=0)throw new RuntimeException('Verified sample expired.');
        return ['epoch'=>$now->getTimestamp(),'source'=>$this->provider,'remaining_ms'=>$remaining];
    }

    private function sharedSample(): array {
        // Cache is per host/boot. Compare monotonic ticks, not employee or OS wall time.
        $boot=is_readable('/proc/sys/kernel/random/boot_id')?trim((string)file_get_contents('/proc/sys/kernel/random/boot_id')):null;
        // On platforms without a reliable boot identity, retain request-local behavior.
        if(!$boot){
            // Windows/PHP has no trustworthy boot identity here. Share only a short failure
            // cooldown, never a UTC value or monotonic anchor across processes/reboots.
            $key='crm:clock:unavailable:v1:'.hash('sha256',(string)gethostname());
            if($this->cooldownActive($key))throw new RuntimeException('Verified clock temporarily unavailable. Retry shortly.');
            try{return $this->trustedFetch();}catch(\Exception $e){$this->cooldown($key);throw $e;}
        }
        $key='crm:clock:v2:'.hash('sha256',gethostname().'|'.$boot);
        $read=function(int $seconds=self::FRESH_SECONDS)use($key){$v=cache()->get($key);$age=is_array($v)&&is_int($v['anchor']??null)&&is_int($v['epoch']??null)&&self::validEpoch($v['epoch'])&&in_array($v['source']??null,['Cloudflare HTTPS','Google HTTPS'],true)?($this->monotonic)()-$v['anchor']:-1;return $age>=0&&$age<$seconds*1000000000?$v:null;};
        if($this->cooldownActive($key.':unavailable'))throw new RuntimeException('Verified clock temporarily unavailable. Retry shortly.');
        try{if($v=$read())return $v;if(cache()->has($key.':retry')&&($v=$read(self::HOLDOVER_SECONDS))&&str_contains($v['source'],'HTTPS')){$v['source'].=' (short holdover)';return $v;}$lock=cache()->lock($key.':lock',12);}catch(\Throwable $e){return $this->trustedFetch();}
        try{return $lock->block(5,function()use($read,$key){if($v=$read())return $v;try{$v=$this->trustedFetch();}catch(\Exception $e){$v=$read(self::HOLDOVER_SECONDS);if(!$v||!str_contains($v['source'],'HTTPS')){$this->cooldown($key.':unavailable');throw $e;}try{cache()->put($key.':retry',true,10);}catch(\Throwable $ignored){}$v['source'].=' (short holdover)';return $v;}try{cache()->put($key,$v,self::HOLDOVER_SECONDS);}catch(\Throwable $e){}return $v;});}
        catch(\Illuminate\Contracts\Cache\LockTimeoutException $e){if($v=$read())return $v;if(($v=$read(self::HOLDOVER_SECONDS))&&str_contains($v['source'],'HTTPS')){$v['source'].=' (short holdover)';return $v;}throw new RuntimeException('Verified clock refresh is busy. Please retry.');}
    }
    private function cooldownActive(string $key):bool {try{return (bool)cache()->get($key);}catch(\Throwable $e){return false;}}
    private function cooldown(string $key):void {try{cache()->put($key,true,10);}catch(\Throwable $e){}}
    private function trustedFetch():array {
        // Attendance is strictly internet-verified, even if a legacy installation
        // still has CRM_TRUST_NTP_SERVER_CLOCK=true in its environment.
        return ($this->fetch)()+['anchor'=>($this->monotonic)()];
    }
    public function source(): string { return $this->usingRelay ? $this->relayProvider : $this->provider; }

    private static function validEpoch(int $epoch): bool { return $epoch >= self::MIN_EPOCH && $epoch < self::MAX_EPOCH; }

    public static function parseTrace(string $body): int
    {
        if (!preg_match('/^ts=([0-9]{10})(?:\.[0-9]+)?\r?$/m', $body, $m) || !self::validEpoch((int)$m[1])) {
            throw new RuntimeException('Invalid Cloudflare timestamp.');
        }
        return (int)$m[1];
    }

    public static function parseHttpDate(string $header): int
    {
        $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T', trim($header), new DateTimeZone('UTC'));
        if (!$date || $date->format('D, d M Y H:i:s \\G\\M\\T') !== trim($header) || !self::validEpoch($date->getTimestamp())) {
            throw new RuntimeException('Invalid HTTPS Date header.');
        }
        return $date->getTimestamp();
    }

    private function fetchFromInternet(): array
    {
        $last = null;
        foreach (['cloudflare' => 'https://www.cloudflare.com/cdn-cgi/trace', 'google' => 'https://www.google.com/generate_204'] as $source => $url) {
            try {
                $start = ($this->monotonic)();
                $r = Http::withHeaders(['Cache-Control'=>'no-cache, no-store, max-age=0','Pragma'=>'no-cache'])
                    ->connectTimeout(2)->timeout(4)->withOptions(['verify'=>true,'allow_redirects'=>false])
                    ->get($url, ['crm_clock_nonce'=>bin2hex(random_bytes(16))]);
                if (($this->monotonic)()-$start > 4000000000 || ($source==='cloudflare' ? $r->status()!==200 : $r->status()!==204)) {
                    throw new RuntimeException('Time source did not return a fresh successful response.');
                }
                $age = trim($r->header('Age') ?? '');
                if ($age !== '' && (!ctype_digit($age) || (int)$age > 0)) throw new RuntimeException('Cached time response rejected.');
                $cache = strtoupper((string)$r->header('CF-Cache-Status'));
                if (in_array($cache,['HIT','STALE','UPDATING','REVALIDATED'],true)) throw new RuntimeException('Cached time response rejected.');
                $headerEpoch = self::parseHttpDate((string)$r->header('Date'));
                $epoch = $source==='cloudflare' ? self::parseTrace($r->body()) : $headerEpoch;
                if (abs($epoch-$headerEpoch)>5) throw new RuntimeException('Inconsistent external time response.');
                return ['epoch'=>$epoch,'source'=>$source==='cloudflare'?'Cloudflare HTTPS':'Google HTTPS'];
            } catch (\Exception $e) {
                $last = $e;
            }
        }
        throw new RuntimeException('Neither trusted HTTPS time source returned a valid timestamp.',0,$last);
    }
}
