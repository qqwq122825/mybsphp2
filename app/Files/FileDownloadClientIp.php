<?php

namespace App\Files;

use App\Accounts\AccountAuthException;
use Illuminate\Http\Request;

final class FileDownloadClientIp
{
    public function resolve(Request $request): string
    {
        // Deliberately share login/heartbeat IP resolution; no download-specific proxy settings.
        $ip = (string) ($request->ip() ?? '');
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new AccountAuthException('FILE_DOWNLOAD_IP_UNAVAILABLE', '无法确认下载来源 IP。', 503);
        }

        return $this->normalize($ip);
    }

    private function normalize(string $ip): string
    {
        $packed = inet_pton($ip);
        if ($packed === false) {
            throw new AccountAuthException('FILE_DOWNLOAD_IP_UNAVAILABLE', '客户端 IP 格式无效。', 503);
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $packed = substr($packed, 12);
        }

        return (string) inet_ntop($packed);
    }
}
