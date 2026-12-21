<?php
// Plugin 1 : Calculateur Réseau & Systèmes ESP (IPv4 / CIDR / VLSM / Conversions de bases — 100 % exact)
require_once __DIR__ . '/PluginInterface.php';

final class NetworkCalcPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'network_calc';
    }

    public function getMeta(): array {
        return [
            'id'              => 'network_calc',
            'name'            => 'Calculateur Réseau & Systèmes',
            'tagline'         => 'IPv4, CIDR, sous-réseaux et conversions binaire/hexa exacts',
            'description'     => 'Calcule exactement adresse réseau, broadcast, masque, wildcard, plage d’hôtes IPv4/CIDR et conversions binaire/décimal/hexadécimal sans erreur de calcul IA.',
            'category'        => 'Réseaux & Systèmes',
            'default_enabled' => true,
            'sample_prompt'   => 'Calcule les caractéristiques complètes du réseau 192.168.10.45/26 et explique chaque étape.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        if (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\s*\/\s*(?:[0-9]|[12][0-9]|3[0-2])\b/', $message) === 1) {
            return true;
        }
        if (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b[\s\S]{0,40}\b(?:255|254|252|248|240|224|192|128|0)\.(?:\d{1,3}\.){2}\d{1,3}\b/', $message) === 1) {
            return true;
        }
        if (preg_match('/\b(?:0b[01]{4,32}|0x[0-9a-f]{2,12})\b/i', $message) === 1) {
            return true;
        }
        if (preg_match('/\b(?:converti|conversion|binaire|hexad[eé]cimal|octal)\b[\s\S]{0,40}\b\d{1,10}\b/iu', $message) === 1) {
            return true;
        }
        return false;
    }

    public static function computeIpv4Cidr(string $ip, int $prefix): ?array {
        if ($prefix < 0 || $prefix > 32) {
            return null;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return null;
        }
        $ipInt     = $long & 0xFFFFFFFF;
        $maskInt   = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
        $wildInt   = (~$maskInt) & 0xFFFFFFFF;
        $netInt    = $ipInt & $maskInt;
        $bcastInt  = $netInt | $wildInt;

        $totalIps = (int) pow(2, 32 - $prefix);
        if ($prefix === 32) {
            $usable = 1;
            $firstHost = long2ip($netInt);
            $lastHost  = long2ip($netInt);
        } elseif ($prefix === 31) {
            $usable = 2; // RFC 3021 point-à-point
            $firstHost = long2ip($netInt);
            $lastHost  = long2ip($bcastInt);
        } else {
            $usable = max(0, $totalIps - 2);
            $firstHost = long2ip($netInt + 1);
            $lastHost  = long2ip($bcastInt - 1);
        }

        $firstOctet = ($ipInt >> 24) & 0xFF;
        $class = match (true) {
            $firstOctet < 128 => 'Classe A',
            $firstOctet < 192 => 'Classe B',
            $firstOctet < 224 => 'Classe C',
            $firstOctet < 240 => 'Classe D (Multicast)',
            default           => 'Classe E (Réservée)',
        };

        $isPrivate = (($ipInt & 0xFF000000) === 0x0A000000)
            || (($ipInt & 0xFFF00000) === 0xAC100000)
            || (($ipInt & 0xFFFF0000) === 0xC0A80000);
        $scope = (($ipInt & 0xFF000000) === 0x7F000000)
            ? 'Loopback (127.0.0.0/8)'
            : ($isPrivate ? 'Privée (RFC 1918)' : 'Publique');

        $toBin = static function (int $v): string {
            return sprintf(
                '%08b.%08b.%08b.%08b',
                ($v >> 24) & 0xFF,
                ($v >> 16) & 0xFF,
                ($v >> 8) & 0xFF,
                $v & 0xFF
            );
        };

        return [
            'input'          => "{$ip}/{$prefix}",
            'ip'             => long2ip($ipInt),
            'prefix'         => $prefix,
            'netmask'        => long2ip($maskInt),
            'netmask_bin'    => $toBin($maskInt),
            'wildcard'       => long2ip($wildInt),
            'network'        => long2ip($netInt),
            'broadcast'      => long2ip($bcastInt),
            'first_host'     => $firstHost,
            'last_host'      => $lastHost,
            'total_ips'      => $totalIps,
            'usable_hosts'   => $usable,
            'class'          => $class,
            'scope'          => $scope,
            'ip_bin'         => $toBin($ipInt),
        ];
    }

    public static function maskToPrefix(string $mask): ?int {
        $long = ip2long($mask);
        if ($long === false) return null;
        $bin = sprintf('%032b', $long & 0xFFFFFFFF);
        if (preg_match('/^1*0*$/', $bin) !== 1) {
            return null; // Masque non contigu
        }
        return substr_count($bin, '1');
    }

    public function execute(string $message, array $context = []): ?array {
        $lines = [];
        $summaries = [];

        // 1. Détection IPv4/CIDR (jusqu'à 4 adresses par message)
        if (preg_match_all('/\b((?:\d{1,3}\.){3}\d{1,3})\s*\/\s*([0-9]|[12][0-9]|3[0-2])\b/', $message, $matches, PREG_SET_ORDER)) {
            $seen = [];
            foreach (array_slice($matches, 0, 4) as $m) {
                $key = $m[1] . '/' . $m[2];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $calc = self::computeIpv4Cidr($m[1], (int) $m[2]);
                if ($calc) {
                    $summaries[] = $calc['input'];
                    $lines[] = "Calcul exact IPv4 {$calc['input']} :\n"
                        . "- Adresse IP : {$calc['ip']} (binaire : {$calc['ip_bin']})\n"
                        . "- Masque : {$calc['netmask']} (/{$calc['prefix']}, binaire : {$calc['netmask_bin']})\n"
                        . "- Masque inverse (wildcard) : {$calc['wildcard']}\n"
                        . "- Adresse réseau : {$calc['network']}/{$calc['prefix']}\n"
                        . "- Adresse de broadcast : {$calc['broadcast']}\n"
                        . "- Plage d'hôtes utilisables : {$calc['first_host']} à {$calc['last_host']}\n"
                        . "- Adresses totales : {$calc['total_ips']} | Hôtes utilisables : {$calc['usable_hosts']}\n"
                        . "- Catégorie : {$calc['class']} · {$calc['scope']}";
                }
            }
        }

        // 2. Détection IPv4 + masque décimal (ex: 192.168.1.5 255.255.255.192)
        if (empty($lines) && preg_match('/\b((?:\d{1,3}\.){3}\d{1,3})\b[\s\S]{0,40}\b((?:255|254|252|248|240|224|192|128|0)\.(?:\d{1,3}\.){2}\d{1,3})\b/', $message, $m)) {
            $prefix = self::maskToPrefix($m[2]);
            if ($prefix !== null) {
                $calc = self::computeIpv4Cidr($m[1], $prefix);
                if ($calc) {
                    $summaries[] = $calc['input'];
                    $lines[] = "Calcul exact IPv4 {$calc['ip']} masque {$m[2]} (/{$prefix}) :\n"
                        . "- Adresse réseau : {$calc['network']}/{$prefix}\n"
                        . "- Broadcast : {$calc['broadcast']}\n"
                        . "- Plage utilisable : {$calc['first_host']} à {$calc['last_host']} ({$calc['usable_hosts']} hôtes)\n"
                        . "- Wildcard : {$calc['wildcard']} | {$calc['class']} · {$calc['scope']}";
                }
            }
        }

        // 3. Conversions de bases (0b..., 0x..., ou décimal explicite)
        if (preg_match_all('/\b(0b[01]{4,32}|0x[0-9a-f]{2,12})\b/i', $message, $bm)) {
            foreach (array_slice(array_unique($bm[1]), 0, 4) as $tok) {
                $val = str_starts_with(strtolower($tok), '0b')
                    ? bindec(substr($tok, 2))
                    : hexdec(substr($tok, 2));
                if (is_int($val) || (is_float($val) && $val <= PHP_INT_MAX)) {
                    $iv = (int) $val;
                    $summaries[] = $tok;
                    $lines[] = "Conversion exacte {$tok} : décimal = {$iv}, binaire = 0b" . decbin($iv)
                        . ', hexadécimal = 0x' . strtoupper(dechex($iv))
                        . ', octal = 0o' . decoct($iv);
                }
            }
        } elseif (empty($lines) && preg_match('/\b(?:converti|conversion|binaire|hexad[eé]cimal|octal)\b[\s\S]{0,40}\b(\d{1,10})\b/iu', $message, $dm)) {
            $iv = (int) $dm[1];
            $summaries[] = (string) $iv;
            $lines[] = "Conversion exacte de {$iv} (base 10) : binaire = 0b" . decbin($iv)
                . ', hexadécimal = 0x' . strtoupper(dechex($iv))
                . ', octal = 0o' . decoct($iv);
        }

        if (empty($lines)) {
            return null;
        }

        $block = "<plugin_context plugin=\"network_calc\" verified=\"true\">\n"
            . "Résultats calculés de façon exacte par le plugin Calculateur Réseau & Systèmes (appuie-toi impérativement sur ces valeurs exactes) :\n"
            . implode("\n\n", $lines)
            . "\n</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Calculateur Réseau',
            'summary'       => implode(', ', array_slice($summaries, 0, 2)),
            'context_block' => $block,
        ];
    }
}
