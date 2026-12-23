<?php
namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class UploadGuard
{
    public static function scanProfilePhoto(UploadedFile $file): void
    {
        // Preserve the explicit development-only avatar exception. It cannot
        // override an explicitly configured scanner or a discovered scanner.
        if (app()->environment('local') && config('crm.profile_photo_allow_unscanned_local')
            && !self::explicitlyConfigured() && self::backend() === null) {
            return;
        }
        self::scan($file, 'photo');
    }

    private static function explicitlyConfigured(): bool
    {
        return !empty(config('crm.clamd_socket')) || !empty(config('crm.clamscan_binary'));
    }

    public static function required(): bool
    {
        return app()->environment('production') || (bool) config('crm.scan_uploads') || self::explicitlyConfigured();
    }

    private static function validEndpoint(string $endpoint): bool
    {
        if (preg_match('~^unix:///[^\r\n\x00]+$~D', $endpoint) === 1) return true;
        return preg_match('~^tcp://(?:127\.0\.0\.1|localhost):([0-9]{1,5})$~D', $endpoint, $m) === 1
            && (int)$m[1] > 0 && (int)$m[1] <= 65535;
    }

    private static function validBinary(mixed $path): bool
    {
        if (!is_string($path) || $path === '' || preg_match('/[\r\n\x00]/', $path)) return false;
        // Absolute administrator-controlled executable; never look in PATH or use user input.
        if (!str_starts_with($path, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~', $path)) return false;
        return in_array(strtolower(basename(str_replace('\\', '/', $path))), ['clamscan', 'clamscan.exe'], true)
            && @is_file($path) && @is_executable($path);
    }

    private static function ping(string $endpoint): bool
    {
        if (!self::validEndpoint($endpoint) || !function_exists('stream_socket_client')) return false;
        $socket = @stream_socket_client($endpoint, $errno, $errstr, 1);
        if (!$socket) return false;
        try {
            stream_set_timeout($socket, 2);
            return fwrite($socket, "zPING\0") === 6 && stream_get_line($socket, 64, "\0") === 'PONG';
        } finally { fclose($socket); }
    }

    /** Explicit configuration is authoritative. Discovery is local-only and opt-out. */
    private static function backend(): ?array
    {
        $socket = config('crm.clamd_socket');
        $binary = config('crm.clamscan_binary');
        if (!empty($socket)) {
            if (!is_string($socket) || !self::validEndpoint($socket)) return ['invalid', ''];
            return ['clamd', $socket];
        }
        if (!empty($binary)) return self::validBinary($binary) ? ['clamscan', $binary] : ['invalid', ''];
        if (!self::required() || !config('crm.clamd_auto_discover', true)) return null;
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/run/clamav/clamd.ctl', '/run/clamav/clamd.sock', '/run/clamd.scan/clamd.sock', '/var/run/clamd/clamd.sock', '/var/clamd', '/var/run/clamd.sock', '/usr/local/cpanel/3rdparty/var/clamd.sock'] as $path) {
                if (@filetype($path) === 'socket' && self::ping('unix://'.$path)) return ['clamd', 'unix://'.$path];
            }
        }
        // Only the conventional local clamd port; never connect to a remote host.
        if (self::ping('tcp://127.0.0.1:3310')) return ['clamd', 'tcp://127.0.0.1:3310'];
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/usr/local/cpanel/3rdparty/bin/clamscan', '/usr/bin/clamscan', '/usr/local/bin/clamscan'] as $path) {
                if (self::validBinary($path)) return ['clamscan', $path];
            }
        } else {
            // Standard installed locations only; never search the current directory or PATH.
            foreach (['C:\Program Files\ClamAV\clamscan.exe','C:\Program Files\ClamAV\bin\clamscan.exe','C:\Program Files (x86)\ClamAV\clamscan.exe'] as $path) {
                if (self::validBinary($path)) return ['clamscan', $path];
            }
        }
        return null;
    }

    /** Diagnostics: actually scan a small synthetic file, not an employee upload. */
    public static function scannerReady(): bool
    {
        $path = null;
        try {
            $backend = self::backend();
            if (!$backend || $backend[0] === 'invalid') return false;
            $path = @tempnam(sys_get_temp_dir(), 'crm-scan-');
            if (!$path || file_put_contents($path, 'CRM scanner health probe'.PHP_EOL) === false) return false;
            self::scanPath($backend, $path, 'attachment');
            return true;
        } catch (\Throwable $e) { return false; }
        finally { if (is_string($path)) @unlink($path); }
    }

    public static function scannerMode(): string
    {
        $backend = self::backend();
        return $backend[0] ?? 'not configured';
    }

    public static function scan(UploadedFile $file, string $field): void
    {
        if (!self::required()) return;
        $backend = self::backend();
        if (!$backend) abort(503, 'Upload scanning is required but no local ClamAV scanner is available. Contact your administrator.');
        if ($backend[0] === 'invalid') abort(503, 'Invalid malware scanner configuration.');
        self::scanPath($backend, $file->getPathname(), $field);
    }

    /** Chat-only compatibility: scanner-first; store only rebuilt pixels if no scanner exists.
     * null means existing original-upload path; returned bytes must replace, never supplement, the original.
     * An explicit scanner, scanner error, or infection NEVER falls through to the image exception.
     */
    public static function prepareChatAttachment(UploadedFile $file, string $mime): ?string
    {
        if (!self::required()) return null;
        $backend = self::backend();
        if ($backend !== null) {
            self::scanPath($backend, $file->getPathname(), 'attachment');
            return null;
        }
        if (self::explicitlyConfigured() || !config('crm.chat_image_fallback', true) || !ChatRasterNormalizer::supports($mime)) {
            abort(503, 'A working malware scanner is required for this file type. Contact your administrator.');
        }
        if (!ChatRasterNormalizer::available($mime)) {
            abort(503, 'Secure image sharing needs PHP GD image support or a working malware scanner. Contact your administrator.');
        }
        $normalized = ChatRasterNormalizer::normalize($file->getPathname(), $mime);
        if ($normalized === null) {
            throw ValidationException::withMessages(['attachment'=>'Image could not be safely rebuilt within the supported size limits. Try a smaller JPG, PNG or WebP.']);
        }
        return $normalized;
    }

    private static function scanPath(array $backend, string $path, string $field): void
    {
        if ($backend[0] === 'invalid') abort(503, 'Invalid malware scanner configuration.');
        if ($backend[0] === 'clamscan') {
            self::scanBinary($backend[1], $path, $field);
            return;
        }
        self::scanDaemon($backend[1], $path, $field);
    }

    private static function scanBinary(string $binary, string $path, string $field): void
    {
        $path = realpath($path);
        if (!$path || !is_file($path) || !is_readable($path)) abort(503, 'Cannot read upload.');
        if (!function_exists('proc_open')) abort(503, 'Local malware scanner cannot execute. Contact your administrator.');
        try {
            // No shell, no filename supplied by the client, no deletion or external upload.
            // Scan-limit alerts also reject files that cannot be fully inspected.
            $process = new Process([$binary, '--stdout', '--no-summary', '--alert-exceeds-max=yes', '--', $path]);
            $process->setTimeout(30);
            $process->run();
            $exit = $process->getExitCode();
            $output = $process->getOutput();
        } catch (\Throwable $e) { abort(503, 'Malware scanner unavailable; upload paused.'); }
        if ($exit === 1) throw ValidationException::withMessages([$field => 'File rejected by malware scanner.']);
        // An exit code alone is insufficient: require a positive result for this exact file.
        if ($exit !== 0 || trim($process->getErrorOutput()) !== '' || !in_array($path.': OK', preg_split('/\r?\n/', trim($output)), true)) {
            abort(503, 'Malware scan could not be completed.');
        }
    }

    /** ClamAV INSTREAM over a trusted local socket. No shell or external uploads. */
    private static function scanDaemon(string $endpoint, string $path, string $field): void
    {
        $socket = @stream_socket_client($endpoint, $errno, $errstr, 2);
        if (!$socket) abort(503, 'Malware scanner unavailable; upload paused.');
        $stream = null;
        try {
            stream_set_timeout($socket, 5);
            self::writeAll($socket, "zINSTREAM\0");
            $stream = @fopen($path, 'rb');
            if (!$stream) abort(503, 'Cannot read upload.');
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) abort(503, 'Cannot read upload.');
                if ($chunk === '') break;
                self::writeAll($socket, pack('N', strlen($chunk)).$chunk);
            }
            self::writeAll($socket, pack('N', 0));
            $result = stream_get_line($socket, 1024, "\0");
            if (is_string($result) && str_ends_with(trim($result), ' FOUND')) throw ValidationException::withMessages([$field => 'File rejected by malware scanner.']);
            if (!is_string($result) || trim($result) !== 'stream: OK') abort(503, 'Malware scan could not be completed.');
        } finally { if (is_resource($stream)) fclose($stream); fclose($socket); }
    }

    private static function writeAll($socket, string $data): void
    {
        $offset = 0;
        while ($offset < strlen($data)) {
            $n = @fwrite($socket, substr($data, $offset));
            if (!$n) abort(503, 'Malware scanner unavailable.');
            $offset += $n;
        }
    }
}
