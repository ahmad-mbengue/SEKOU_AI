<?php
// Client HTTP sortant durci anti-SSRF pour les plugins externes (GitHub, Lecteur Web)

final class SafeHttpClient {
    public static function isPublicIp(string $ip): bool {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function validateUrl(string $url): array {
        $url = trim($url);
        if ($url === '' || strlen($url) > 1500) {
            return ['ok' => false, 'error' => 'URL vide ou trop longue.'];
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['ok' => false, 'error' => 'URL mal formée.'];
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return ['ok' => false, 'error' => 'Seul le protocole HTTPS est autorisé.'];
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return ['ok' => false, 'error' => 'Identifiants intégrés dans l’URL interdits.'];
        }
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return ['ok' => false, 'error' => 'Hôte interne interdit.'];
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($port !== 443) {
            return ['ok' => false, 'error' => 'Seul le port HTTPS standard (443) est autorisé.'];
        }

        // Si l'hôte est déjà une IP littérale, on vérifie directement qu'elle est publique
        $cleanHost = trim($host, '[]');
        if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($cleanHost)) {
                return ['ok' => false, 'error' => 'Adresse IP privée ou réservée bloquée (anti-SSRF).'];
            }
            return ['ok' => true, 'host' => $host, 'ips' => [$cleanHost]];
        }

        // Résolution DNS et blocage si une seule IP résolue est privée/locale/réservée
        $ips = @gethostbynamel($host);
        if (!is_array($ips) || empty($ips)) {
            return ['ok' => false, 'error' => 'Impossible de résoudre le nom de domaine.'];
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return ['ok' => false, 'error' => 'Résolution DNS vers une IP privée bloquée (anti-SSRF).'];
            }
        }
        return ['ok' => true, 'host' => $host, 'ips' => $ips];
    }

    public static function get(string $url, array $headers = [], int $timeoutSeconds = 8, int $maxBytes = 262144): array {
        $check = self::validateUrl($url);
        if (empty($check['ok'])) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $check['error']];
        }

        if (function_exists('db_release')) {
            db_release();
        }

        $body = '';
        $overflow = false;
        $ch = curl_init($url);
        $reqHeaders = array_merge([
            'User-Agent: SekouAI-ESP-Dakar/1.0 (+https://github.com/ahmad-mbengue/SEKOU_AI)',
            'Accept: application/json, text/plain, text/html;q=0.9',
        ], $headers);

        // Épingle l'IP résolue vérifiée (protection DNS rebinding)
        $resolve = [$check['host'] . ':443:' . $check['ips'][0]];

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false, // Aucune redirection non vérifiée (anti-SSRF)
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => max(3, min(15, $timeoutSeconds)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER     => $reqHeaders,
            CURLOPT_RESOLVE        => $resolve,
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body, &$overflow, $maxBytes): int {
                $remaining = $maxBytes - strlen($body);
                if ($remaining <= 0) {
                    $overflow = true;
                    return 0;
                }
                if (strlen($chunk) > $remaining) {
                    $body .= substr($chunk, 0, $remaining);
                    $overflow = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct     = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        $err    = curl_error($ch);
        curl_close($ch);

        if ($status >= 200 && $status < 300 && ($body !== '' || !$overflow)) {
            return ['ok' => true, 'status' => $status, 'content_type' => $ct, 'body' => $body, 'truncated' => $overflow];
        }
        if ($overflow && $status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'content_type' => $ct, 'body' => $body, 'truncated' => true];
        }
        return [
            'ok'     => false,
            'status' => $status,
            'body'   => '',
            'error'  => $err !== '' ? $err : "HTTP {$status}",
        ];
    }
}
