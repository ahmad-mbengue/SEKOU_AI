<?php
// Outils universels de lecture et conversion de fichiers (100% PHP pur, sans dépendance externe)

const SEKOU_NATIVE_GEMINI_MIMES = [
    'application/pdf',
    'image/png',
    'image/jpeg',
    'image/jpg',
    'image/webp',
    'image/gif',
    'image/heic',
    'image/heif',
    'audio/wav',
    'audio/mp3',
    'audio/mpeg',
    'audio/aac',
    'audio/ogg',
    'audio/flac',
    'video/mp4',
    'video/mpeg',
    'video/webm',
    'video/quicktime',
];

function sekou_guess_mime_from_ext(string $ext, string $fallback = 'application/octet-stream'): string {
    static $map = [
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
        'heic' => 'image/heic',
        'mp3'  => 'audio/mpeg',
        'wav'  => 'audio/wav',
        'ogg'  => 'audio/ogg',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt'  => 'application/vnd.oasis.opendocument.text',
        'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp'  => 'application/vnd.oasis.opendocument.presentation',
        'csv'  => 'text/csv',
        'tsv'  => 'text/tab-separated-values',
        'txt'  => 'text/plain',
        'md'   => 'text/markdown',
        'json' => 'application/json',
        'xml'  => 'application/xml',
        'html' => 'text/html',
        'htm'  => 'text/html',
    ];
    return $map[strtolower($ext)] ?? ($fallback !== '' ? $fallback : 'application/octet-stream');
}

// ===== Lecteur & Générateur ZIP pur PHP (zlib) =====

function sekou_zip_read_entries(string $binary): array {
    $len = strlen($binary);
    if ($len < 22) {
        return [];
    }
    $eocdPos = strrpos($binary, "\x50\x4b\x05\x06");
    if ($eocdPos === false || $eocdPos + 22 > $len) {
        return [];
    }
    $eocd = unpack('vdisk/vcdDisk/ventriesOnDisk/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($binary, $eocdPos + 4, 18));
    if (!$eocd) {
        return [];
    }
    $offset = (int) $eocd['cdOffset'];
    $total  = (int) $eocd['totalEntries'];
    $entries = [];

    for ($i = 0; $i < $total && $offset + 46 <= $len; $i++) {
        if (substr($binary, $offset, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $cd = unpack(
            'vverMade/vverNeed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternAttr/VexternAttr/VlocalOffset',
            substr($binary, $offset + 4, 42)
        );
        if (!$cd) {
            break;
        }
        $name = substr($binary, $offset + 46, $cd['nameLen']);
        $offset += 46 + $cd['nameLen'] + $cd['extraLen'] + $cd['commentLen'];

        $locOffset = (int) $cd['localOffset'];
        if ($locOffset + 30 > $len || substr($binary, $locOffset, 4) !== "\x50\x4b\x03\x04") {
            continue;
        }
        $loc = unpack('vver/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($binary, $locOffset + 4, 26));
        if (!$loc) {
            continue;
        }
        $dataStart = $locOffset + 30 + $loc['nameLen'] + $loc['extraLen'];
        $compSize  = (int) ($cd['compSize'] ?: $loc['compSize']);
        if ($dataStart + $compSize > $len) {
            continue;
        }
        $raw = substr($binary, $dataStart, $compSize);
        if ((int) $cd['method'] === 0) {
            $entries[$name] = $raw;
        } elseif ((int) $cd['method'] === 8) {
            $inflated = @gzinflate($raw);
            if ($inflated !== false) {
                $entries[$name] = $inflated;
            }
        }
    }
    return $entries;
}

function sekou_zip_build(array $files): string {
    $localData = '';
    $centralDir = '';
    $offset = 0;
    $count = 0;

    foreach ($files as $name => $content) {
        $name = str_replace('\\', '/', (string) $name);
        $content = (string) $content;
        $uncLen = strlen($content);
        $crc = crc32($content);
        if ($crc < 0) {
            $crc += 4294967296;
        }
        $comp = gzdeflate($content, 6);
        $method = 8;
        if ($comp === false) {
            $comp = $content;
            $method = 0;
        }
        $compLen = strlen($comp);
        $nameLen = strlen($name);

        // Local file header (UTF-8 flag 0x0800)
        $localHeader = "\x50\x4b\x03\x04"
            . pack('vvvvvVVVvv', 20, 0x0800, $method, 0, 0x5421, $crc, $compLen, $uncLen, $nameLen, 0)
            . $name;
        $localData .= $localHeader . $comp;

        $centralDir .= "\x50\x4b\x01\x02"
            . pack('vvvvvvVVVvvvvvVV', 20, 20, 0x0800, $method, 0, 0x5421, $crc, $compLen, $uncLen, $nameLen, 0, 0, 0, 0, 0, $offset)
            . $name;

        $offset += strlen($localHeader) + $compLen;
        $count++;
    }

    $eocd = "\x50\x4b\x05\x06"
        . pack('vvvvVVv', 0, 0, $count, $count, strlen($centralDir), $offset, 0);

    return $localData . $centralDir . $eocd;
}

// ===== Extracteurs Office & Universels =====

function sekou_extract_docx_text(string $binary): string {
    $entries = sekou_zip_read_entries($binary);
    if (!isset($entries['word/document.xml'])) {
        return '';
    }
    $dom = new DOMDocument();
    if (!@$dom->loadXML($entries['word/document.xml'])) {
        return '';
    }
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    $out = [];
    $bodyNodes = $xp->query('/w:document/w:body/*');
    if (!$bodyNodes) {
        return '';
    }
    foreach ($bodyNodes as $node) {
        if ($node->localName === 'p') {
            $styleNode = $xp->query('.//w:pPr/w:pStyle/@w:val', $node)->item(0);
            $style = $styleNode ? strtolower($styleNode->nodeValue) : '';
            $runs = [];
            foreach ($xp->query('.//w:t', $node) as $t) {
                $runs[] = $t->textContent;
            }
            $line = trim(implode('', $runs));
            if ($line !== '') {
                if (preg_match('/heading\s*1|titre\s*1/', $style)) {
                    $out[] = '# ' . $line;
                } elseif (preg_match('/heading\s*2|titre\s*2/', $style)) {
                    $out[] = '## ' . $line;
                } elseif (preg_match('/heading\s*[3-6]|titre\s*[3-6]/', $style)) {
                    $out[] = '### ' . $line;
                } else {
                    $out[] = $line;
                }
            }
        } elseif ($node->localName === 'tbl') {
            $rows = [];
            foreach ($xp->query('.//w:tr', $node) as $tr) {
                $cells = [];
                foreach ($xp->query('./w:tc', $tr) as $tc) {
                    $parts = [];
                    foreach ($xp->query('.//w:t', $tc) as $t) {
                        $parts[] = $t->textContent;
                    }
                    $cells[] = str_replace(["\r", "\n", "|"], [' ', ' ', '/'], trim(implode(' ', $parts)));
                }
                if (!empty($cells)) {
                    $rows[] = $cells;
                }
            }
            if (!empty($rows)) {
                $cols = max(array_map('count', $rows));
                foreach ($rows as $rIdx => $row) {
                    $padded = array_pad($row, $cols, '');
                    $out[] = '| ' . implode(' | ', $padded) . ' |';
                    if ($rIdx === 0) {
                        $out[] = '| ' . implode(' | ', array_fill(0, $cols, '---')) . ' |';
                    }
                }
            }
        }
    }
    return trim(implode("\n\n", $out));
}

function sekou_col_letters_to_index(string $ref): int {
    if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
        return 0;
    }
    $letters = strtoupper($m[1]);
    $idx = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $idx = $idx * 26 + (ord($letters[$i]) - 64);
    }
    return max(0, $idx - 1);
}

function sekou_extract_xlsx_sheets(string $binary): array {
    $entries = sekou_zip_read_entries($binary);
    if (empty($entries)) {
        return [];
    }

    $sharedStrings = [];
    if (isset($entries['xl/sharedStrings.xml'])) {
        $ssXml = @simplexml_load_string($entries['xl/sharedStrings.xml']);
        if ($ssXml) {
            foreach ($ssXml->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string) $si->t;
                } else {
                    $txt = '';
                    foreach ($si->r as $r) {
                        $txt .= (string) $r->t;
                    }
                    $sharedStrings[] = $txt;
                }
            }
        }
    }

    $sheetFiles = [];
    foreach (array_keys($entries) as $name) {
        if (preg_match('#^xl/worksheets/sheet(\d+)\.xml$#i', $name, $m)) {
            $sheetFiles[(int) $m[1]] = $name;
        }
    }
    ksort($sheetFiles);

    $sheetNames = [];
    if (isset($entries['xl/workbook.xml'])) {
        $wb = @simplexml_load_string($entries['xl/workbook.xml']);
        if ($wb && isset($wb->sheets->sheet)) {
            $idx = 1;
            foreach ($wb->sheets->sheet as $s) {
                $attrs = $s->attributes();
                $sheetNames[$idx++] = (string) ($attrs['name'] ?? ("Feuille $idx"));
            }
        }
    }

    $result = [];
    foreach ($sheetFiles as $num => $path) {
        $sx = @simplexml_load_string($entries[$path]);
        if (!$sx || !isset($sx->sheetData->row)) {
            continue;
        }
        $rows = [];
        $maxCols = 0;
        foreach ($sx->sheetData->row as $row) {
            $rowArr = [];
            foreach ($row->c as $c) {
                $attrs = $c->attributes();
                $ref = (string) ($attrs['r'] ?? '');
                $colIdx = $ref !== '' ? sekou_col_letters_to_index($ref) : count($rowArr);
                $type = (string) ($attrs['t'] ?? '');
                $val = '';
                if ($type === 's') {
                    $sIdx = (int) ($c->v ?? -1);
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = (string) ($c->is->t ?? '');
                } elseif ($type === 'b') {
                    $val = ((string) $c->v === '1') ? 'VRAI' : 'FAUX';
                } else {
                    $val = (string) ($c->v ?? '');
                }
                $rowArr[$colIdx] = trim(str_replace(["\r", "\n"], [' ', ' '], $val));
                if ($colIdx + 1 > $maxCols) {
                    $maxCols = $colIdx + 1;
                }
            }
            if (!empty($rowArr)) {
                $dense = [];
                for ($k = 0; $k < $maxCols; $k++) {
                    $dense[] = $rowArr[$k] ?? '';
                }
                $rows[] = $dense;
            }
        }
        if (!empty($rows)) {
            foreach ($rows as &$r) {
                $r = array_pad($r, $maxCols, '');
            }
            unset($r);
            $result[] = [
                'name' => $sheetNames[$num] ?? "Feuille $num",
                'rows' => $rows,
            ];
        }
    }
    return $result;
}

function sekou_extract_xlsx_markdown(string $binary): string {
    $sheets = sekou_extract_xlsx_sheets($binary);
    if (empty($sheets)) {
        return '';
    }
    $out = [];
    foreach ($sheets as $sheet) {
        $out[] = '## ' . $sheet['name'];
        $rows = $sheet['rows'];
        $cols = count($rows[0]);
        foreach ($rows as $idx => $r) {
            $escaped = array_map(fn($v) => str_replace('|', '/', (string) $v), $r);
            $out[] = '| ' . implode(' | ', $escaped) . ' |';
            if ($idx === 0) {
                $out[] = '| ' . implode(' | ', array_fill(0, $cols, '---')) . ' |';
            }
        }
    }
    return implode("\n", $out);
}

function sekou_extract_pptx_text(string $binary): string {
    $entries = sekou_zip_read_entries($binary);
    $slides = [];
    foreach ($entries as $name => $xml) {
        if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
            $slides[(int) $m[1]] = $xml;
        }
    }
    ksort($slides);
    $out = [];
    foreach ($slides as $num => $xml) {
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml)) {
            continue;
        }
        $texts = [];
        foreach ($dom->getElementsByTagName('t') as $node) {
            $t = trim($node->textContent);
            if ($t !== '') {
                $texts[] = $t;
            }
        }
        if (!empty($texts)) {
            $out[] = "### Diapositive $num\n" . implode("\n", $texts);
        }
    }
    return implode("\n\n", $out);
}

function sekou_extract_odf_text(string $binary): string {
    $entries = sekou_zip_read_entries($binary);
    if (!isset($entries['content.xml'])) {
        return '';
    }
    $dom = new DOMDocument();
    if (!@$dom->loadXML($entries['content.xml'])) {
        return '';
    }
    $lines = [];
    foreach ($dom->getElementsByTagName('*') as $el) {
        if (in_array($el->localName, ['p', 'h'], true)) {
            $t = trim($el->textContent);
            if ($t !== '') {
                $lines[] = ($el->localName === 'h' ? '## ' : '') . $t;
            }
        }
    }
    return implode("\n", $lines);
}

function sekou_prepare_file_for_gemini(array $file): array {
    $name = trim((string) ($file['name'] ?? 'fichier'));
    $mime = strtolower(trim((string) ($file['type'] ?? '')));
    $data = (string) ($file['data'] ?? '');
    if (strpos($data, ',') !== false) {
        $data = explode(',', $data, 2)[1];
    }
    if ($data === '') {
        return ['part' => null, 'raw_binary' => '', 'ext' => '', 'mime' => $mime, 'name' => $name];
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $effectiveMime = ($mime !== '' && $mime !== 'application/octet-stream')
        ? $mime
        : sekou_guess_mime_from_ext($ext, 'application/octet-stream');

    if (in_array($effectiveMime, SEKOU_NATIVE_GEMINI_MIMES, true)) {
        return [
            'part' => ['inlineData' => ['mimeType' => $effectiveMime, 'data' => $data]],
            'base64' => $data,
            'ext'    => $ext,
            'mime'   => $effectiveMime,
            'name'   => $name,
        ];
    }

    $binary = base64_decode($data, true);
    if ($binary === false) {
        return ['part' => null, 'ext' => $ext, 'mime' => $effectiveMime, 'name' => $name];
    }

    $extracted = '';
    if ($ext === 'docx' || strpos($effectiveMime, 'wordprocessingml') !== false) {
        $extracted = sekou_extract_docx_text($binary);
    } elseif ($ext === 'xlsx' || $ext === 'xlsm' || strpos($effectiveMime, 'spreadsheetml') !== false) {
        $extracted = sekou_extract_xlsx_markdown($binary);
    } elseif ($ext === 'pptx' || strpos($effectiveMime, 'presentationml') !== false) {
        $extracted = sekou_extract_pptx_text($binary);
    } elseif (in_array($ext, ['odt', 'ods', 'odp'], true)) {
        $extracted = sekou_extract_odf_text($binary);
    } elseif ($ext === 'rtf') {
        $plain = preg_replace('/\{\\\\[^}]+\}|\\\\[a-z]+\d*\s?|[{}]/i', '', $binary);
        $extracted = trim((string) $plain);
    } elseif (strpos($effectiveMime, 'text/') === 0
        || in_array($effectiveMime, ['application/json', 'application/xml', 'application/javascript', 'application/x-httpd-php'], true)
        || strpos($binary, "\0") === false
    ) {
        $extracted = mb_check_encoding($binary, 'UTF-8')
            ? trim($binary)
            : trim((string) @iconv('Windows-1252', 'UTF-8//IGNORE', $binary));
    } else {
        // Extraction best-effort de chaînes lisibles pour anciens formats binaires (.doc/.xls)
        if (preg_match_all('/[\x20-\x7E\xA0-\xFF]{6,}/u', $binary, $m)) {
            $extracted = implode("\n", array_slice($m[0], 0, 400));
        }
    }

    if ($extracted === '') {
        $extracted = "[Fichier binaire reçu : {$name} ({$effectiveMime}, " . strlen($binary) . " octets) — contenu texte non extractible directement.]";
    } elseif (mb_strlen($extracted) > 120000) {
        $extracted = mb_substr($extracted, 0, 120000) . "\n\n[… contenu tronqué à 120 000 caractères …]";
    }

    return [
        'part'           => ['text' => "[Contenu du fichier joint : {$name} ({$effectiveMime})]\n\n" . $extracted],
        'extracted_text' => $extracted,
        'ext'            => $ext,
        'mime'           => $effectiveMime,
        'name'           => $name,
    ];
}

// ===== Générateur PDF pur PHP (Markdown + Tableaux + Images JPEG/PNG) =====

function sekou_pdf_encode_winansi(string $text): string {
    $text = str_replace(
        ['•', '◦', '▪', '—', '–', '«', '»', '’', '‘', '“', '”', '…', '€', '→', '≤', '≥', '×'],
        ['-', '-', '-', '-', '-', '"', '"', "'", "'", '"', '"', '...', 'EUR', '->', '<=', '>=', 'x'],
        $text
    );
    $win = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
    if ($win === false) {
        $win = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    }
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $win);
}

function sekou_pdf_wrap_lines(string $text, float $maxWidthPt, float $fontSizePt): array {
    $charW = $fontSizePt * 0.51;
    $maxChars = max(8, (int) floor($maxWidthPt / $charW));
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (empty($words)) {
        return [''];
    }
    $lines = [];
    $cur = '';
    foreach ($words as $w) {
        $cand = $cur === '' ? $w : ($cur . ' ' . $w);
        if (mb_strlen($cand) <= $maxChars) {
            $cur = $cand;
        } else {
            if ($cur !== '') {
                $lines[] = $cur;
            }
            while (mb_strlen($w) > $maxChars) {
                $lines[] = mb_substr($w, 0, $maxChars);
                $w = mb_substr($w, $maxChars);
            }
            $cur = $w;
        }
    }
    if ($cur !== '') {
        $lines[] = $cur;
    }
    return $lines;
}

function sekou_pdf_build_document(array $pagesStreams, array $images = []): string {
    $objects = [];
    $nextId = 1;

    $catalogId = $nextId++;
    $pagesId   = $nextId++;
    $fontRegId = $nextId++;
    $fontBoldId = $nextId++;
    $fontMonoId = $nextId++;

    $objects[$fontRegId]  = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[$fontBoldId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
    $objects[$fontMonoId] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>";

    $imageXObjs = [];
    foreach ($images as $alias => $img) {
        $smaskId = null;
        if (!empty($img['alpha'])) {
            $smaskId = $nextId++;
            $aLen = strlen($img['alpha']);
            $objects[$smaskId] = "<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} "
                . "/ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length {$aLen} >>\nstream\n{$img['alpha']}\nendstream";
        }
        $imgId = $nextId++;
        $dLen = strlen($img['data']);
        $smaskRef = $smaskId ? " /SMask {$smaskId} 0 R" : '';
        $objects[$imgId] = "<< /Type /XObject /Subtype /Image /Width {$img['width']} /Height {$img['height']} "
            . "/ColorSpace /{$img['colorSpace']} /BitsPerComponent {$img['bpc']} /Filter /{$img['filter']}{$smaskRef} /Length {$dLen} >>\nstream\n{$img['data']}\nendstream";
        $imageXObjs[$alias] = $imgId;
    }

    $xobjRes = '';
    if (!empty($imageXObjs)) {
        $pairs = [];
        foreach ($imageXObjs as $alias => $id) {
            $pairs[] = "/{$alias} {$id} 0 R";
        }
        $xobjRes = ' /XObject << ' . implode(' ', $pairs) . ' >>';
    }
    $resources = "<< /Font << /F1 {$fontRegId} 0 R /F2 {$fontBoldId} 0 R /F3 {$fontMonoId} 0 R >>{$xobjRes} >>";

    $pageIds = [];
    foreach ($pagesStreams as $stream) {
        $contentId = $nextId++;
        $pageId    = $nextId++;
        $sLen      = strlen($stream);
        $objects[$contentId] = "<< /Length {$sLen} >>\nstream\n{$stream}\nendstream";
        $objects[$pageId]    = "<< /Type /Page /Parent {$pagesId} 0 R /MediaBox [0 0 595 842] /Resources {$resources} /Contents {$contentId} 0 R >>";
        $pageIds[] = $pageId;
    }

    $kids = implode(' ', array_map(fn($id) => "{$id} 0 R", $pageIds));
    $objects[$pagesId]   = "<< /Type /Pages /Kids [ {$kids} ] /Count " . count($pageIds) . " >>";
    $objects[$catalogId] = "<< /Type /Catalog /Pages {$pagesId} 0 R >>";

    ksort($objects);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $maxId = max(array_keys($objects));
    $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= $maxId; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
    }
    $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root {$catalogId} 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
    return $pdf;
}

function sekou_generate_pdf_from_markdown(string $markdown, string $docTitle = 'Document Sekou'): string {
    $marginL = 44.0;
    $marginR = 44.0;
    $pageW   = 595.0;
    $contentW = $pageW - $marginL - $marginR;
    $topY    = 792.0;
    $botY    = 50.0;

    $pages = [];
    $curStream = '';
    $y = $topY;

    $newPage = function () use (&$pages, &$curStream, &$y, $topY): void {
        if ($curStream !== '') {
            $pages[] = $curStream;
        }
        $curStream = '';
        $y = $topY;
    };

    $drawText = function (float $x, float $yy, string $font, float $size, string $text, string $rgb = '0.08 0.09 0.12') use (&$curStream): void {
        $enc = sekou_pdf_encode_winansi($text);
        $curStream .= "BT /{$font} {$size} Tf {$rgb} rg {$x} {$yy} Td ({$enc}) Tj ET\n";
    };

    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
    $i = 0;
    $total = count($lines);

    while ($i < $total) {
        $line = $lines[$i];
        $trim = trim($line);

        if ($trim === '') {
            $y -= 6;
            if ($y < $botY) $newPage();
            $i++;
            continue;
        }

        // Séparateur ---
        if (preg_match('/^([-*_])\1{2,}$/', $trim)) {
            if ($y - 12 < $botY) $newPage();
            $y -= 4;
            $curStream .= "0.82 0.85 0.90 RG 0.8 w {$marginL} {$y} m " . ($pageW - $marginR) . " {$y} l S\n";
            $y -= 8;
            $i++;
            continue;
        }

        // Bloc de code ```
        if (strpos($trim, '```') === 0) {
            $i++;
            $codeLines = [];
            while ($i < $total && strpos(trim($lines[$i]), '```') !== 0) {
                $codeLines[] = $lines[$i];
                $i++;
            }
            if ($i < $total) $i++;
            foreach ($codeLines as $cl) {
                foreach (sekou_pdf_wrap_lines($cl === '' ? ' ' : $cl, $contentW - 14, 9.0) as $wl) {
                    if ($y - 13 < $botY) $newPage();
                    $curStream .= "0.95 0.96 0.98 rg {$marginL} " . ($y - 3) . " {$contentW} 13 re f\n";
                    $drawText($marginL + 7, $y, 'F3', 9.0, $wl, '0.12 0.14 0.18');
                    $y -= 13;
                }
            }
            $y -= 6;
            continue;
        }

        // Tableau Markdown (| ... |)
        if (strpos($trim, '|') === 0 && substr_count($trim, '|') >= 2) {
            $tableRows = [];
            while ($i < $total && strpos(trim($lines[$i]), '|') === 0) {
                $rowTrim = trim($lines[$i]);
                if (preg_match('/^\|[\s:\-\|]+\|?$/', $rowTrim)) {
                    $i++;
                    continue;
                }
                $cells = array_map(
                    fn($c) => trim(str_replace(['**', '__', '`'], '', $c)),
                    explode('|', trim($rowTrim, '|'))
                );
                $tableRows[] = $cells;
                $i++;
            }
            if (!empty($tableRows)) {
                $colCount = max(array_map('count', $tableRows));
                $colW = $contentW / max(1, $colCount);
                $fontSize = $colCount >= 6 ? 8.0 : 9.0;
                $lineH = $fontSize + 3.5;

                foreach ($tableRows as $rIdx => $row) {
                    $row = array_pad($row, $colCount, '');
                    $wrappedCells = [];
                    $maxLines = 1;
                    foreach ($row as $cell) {
                        $wl = sekou_pdf_wrap_lines($cell, $colW - 8, $fontSize);
                        $wrappedCells[] = $wl;
                        if (count($wl) > $maxLines) {
                            $maxLines = count($wl);
                        }
                    }
                    $rowH = max(18.0, $maxLines * $lineH + 8.0);
                    if ($y - $rowH < $botY) {
                        $newPage();
                    }
                    $rowBottom = $y - $rowH;
                    $isHeader = ($rIdx === 0);
                    if ($isHeader) {
                        $curStream .= "0.19 0.28 0.77 rg {$marginL} {$rowBottom} {$contentW} {$rowH} re f\n";
                    } elseif ($rIdx % 2 === 1) {
                        $curStream .= "0.96 0.97 0.99 rg {$marginL} {$rowBottom} {$contentW} {$rowH} re f\n";
                    }
                    $curStream .= "0.78 0.81 0.88 RG 0.6 w\n";
                    for ($c = 0; $c < $colCount; $c++) {
                        $cx = $marginL + $c * $colW;
                        $curStream .= "{$cx} {$rowBottom} {$colW} {$rowH} re S\n";
                        $ty = $y - 4.5 - $fontSize;
                        foreach ($wrappedCells[$c] as $wl) {
                            $drawText(
                                $cx + 4,
                                $ty,
                                $isHeader ? 'F2' : 'F1',
                                $fontSize,
                                $wl,
                                $isHeader ? '1 1 1' : '0.10 0.11 0.15'
                            );
                            $ty -= $lineH;
                        }
                    }
                    $y = $rowBottom;
                }
                $y -= 8;
            }
            continue;
        }

        // Titres
        if (preg_match('/^(#{1,4})\s*(.+)$/', $trim, $hm)) {
            $lvl = strlen($hm[1]);
            $txt = str_replace(['**', '__', '`'], '', trim($hm[2]));
            $size = $lvl === 1 ? 15.5 : ($lvl === 2 ? 13.0 : 11.0);
            $lead = $size + 5.0;
            $y -= 4;
            foreach (sekou_pdf_wrap_lines($txt, $contentW, $size) as $wl) {
                if ($y - $lead < $botY) $newPage();
                $drawText($marginL, $y, 'F2', $size, $wl, $lvl === 1 ? '0.15 0.24 0.65' : '0.08 0.09 0.12');
                $y -= $lead;
            }
            $y -= 3;
            $i++;
            continue;
        }

        // Puces / listes / paragraphes
        $isBullet = preg_match('/^[-*•]\s+(.+)$/', $trim, $bm);
        $cleanLine = $isBullet ? ('- ' . $bm[1]) : $trim;
        $hasBold = preg_match('/^\*\*(.+?)\*\*$/', $cleanLine) === 1;
        $cleanLine = str_replace(['**', '__', '`'], '', $cleanLine);
        $indent = $isBullet ? 10.0 : 0.0;
        $wrapped = sekou_pdf_wrap_lines($cleanLine, $contentW - $indent, 10.5);
        foreach ($wrapped as $idx => $wl) {
            if ($y - 14.5 < $botY) $newPage();
            $drawText($marginL + ($idx > 0 && $isBullet ? 18.0 : $indent), $y, $hasBold ? 'F2' : 'F1', 10.5, $wl);
            $y -= 14.5;
        }
        $i++;
    }

    if ($curStream !== '' || empty($pages)) {
        $pages[] = $curStream;
    }

    $totalPages = count($pages);
    foreach ($pages as $idx => &$pStream) {
        $footer = sekou_pdf_encode_winansi($docTitle . '  |  Sekou ESP Dakar  |  Page ' . ($idx + 1) . '/' . $totalPages);
        $pStream .= "0.85 0.87 0.92 RG 0.5 w {$marginL} 34 m " . ($pageW - $marginR) . " 34 l S\n";
        $pStream .= "BT /F1 8.5 Tf 0.45 0.48 0.55 rg {$marginL} 22 Td ({$footer}) Tj ET\n";
    }
    unset($pStream);

    return sekou_pdf_build_document($pages);
}

function sekou_decode_png_for_pdf(string $pngBytes): ?array {
    if (substr($pngBytes, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return null;
    }
    $pos = 8;
    $len = strlen($pngBytes);
    $width = 0; $height = 0; $bpc = 8; $colorType = 2; $interlace = 0;
    $idat = '';
    $palette = '';

    while ($pos + 8 <= $len) {
        $chunkLen = unpack('N', substr($pngBytes, $pos, 4))[1];
        $type = substr($pngBytes, $pos + 4, 4);
        $data = substr($pngBytes, $pos + 8, $chunkLen);
        $pos += 12 + $chunkLen;

        if ($type === 'IHDR' && strlen($data) >= 13) {
            $h = unpack('Nw/Nh/Cbpc/Cct/Ccomp/Cfilt/Cinter', $data);
            $width = $h['w']; $height = $h['h']; $bpc = $h['bpc'];
            $colorType = $h['ct']; $interlace = $h['inter'];
        } elseif ($type === 'PLTE') {
            $palette = $data;
        } elseif ($type === 'IDAT') {
            $idat .= $data;
        } elseif ($type === 'IEND') {
            break;
        }
    }

    if ($width <= 0 || $height <= 0 || $bpc !== 8 || $interlace !== 0 || $idat === '') {
        return null;
    }
    $raw = @gzuncompress($idat);
    if ($raw === false) {
        return null;
    }

    $bppMap = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];
    if (!isset($bppMap[$colorType])) {
        return null;
    }
    $bpp = $bppMap[$colorType];
    $stride = $width * $bpp;
    if (strlen($raw) < ($stride + 1) * $height) {
        return null;
    }

    $paeth = function (int $a, int $b, int $c): int {
        $p = $a + $b - $c;
        $pa = abs($p - $a); $pb = abs($p - $b); $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) return $a;
        return ($pb <= $pc) ? $b : $c;
    };

    $prevRow = array_fill(0, $stride, 0);
    $rgbOut = '';
    $alphaOut = '';

    for ($y = 0; $y < $height; $y++) {
        $rowStart = $y * ($stride + 1);
        $filter = ord($raw[$rowStart]);
        $row = [];
        for ($x = 0; $x < $stride; $x++) {
            $val = ord($raw[$rowStart + 1 + $x]);
            $left = $x >= $bpp ? $row[$x - $bpp] : 0;
            $up   = $prevRow[$x];
            $upL  = $x >= $bpp ? $prevRow[$x - $bpp] : 0;
            $rec = match ($filter) {
                0 => $val,
                1 => ($val + $left) & 0xFF,
                2 => ($val + $up) & 0xFF,
                3 => ($val + (($left + $up) >> 1)) & 0xFF,
                4 => ($val + $paeth($left, $up, $upL)) & 0xFF,
                default => $val,
            };
            $row[$x] = $rec;
        }
        $prevRow = $row;

        if ($colorType === 2 || $colorType === 0) {
            $rgbOut .= pack('C*', ...$row);
        } elseif ($colorType === 6) {
            for ($x = 0; $x < $stride; $x += 4) {
                $rgbOut   .= chr($row[$x]) . chr($row[$x + 1]) . chr($row[$x + 2]);
                $alphaOut .= chr($row[$x + 3]);
            }
        } elseif ($colorType === 4) {
            for ($x = 0; $x < $stride; $x += 2) {
                $rgbOut   .= chr($row[$x]);
                $alphaOut .= chr($row[$x + 1]);
            }
        } elseif ($colorType === 3 && $palette !== '') {
            $pLen = strlen($palette);
            for ($x = 0; $x < $stride; $x++) {
                $pIdx = $row[$x] * 3;
                $rgbOut .= ($pIdx + 3 <= $pLen) ? substr($palette, $pIdx, 3) : "\x00\x00\x00";
            }
        }
    }

    $compRgb = gzcompress($rgbOut, 6);
    if ($compRgb === false) {
        return null;
    }
    $compAlpha = $alphaOut !== '' ? gzcompress($alphaOut, 6) : null;

    return [
        'width'      => $width,
        'height'     => $height,
        'bpc'        => 8,
        'colorSpace' => ($colorType === 0 || $colorType === 4) ? 'DeviceGray' : 'DeviceRGB',
        'filter'     => 'FlateDecode',
        'data'       => $compRgb,
        'alpha'      => $compAlpha ?: null,
    ];
}

function sekou_generate_pdf_from_images(array $imageFiles): ?string {
    $pdfImages = [];
    $pages = [];
    $idx = 1;

    foreach ($imageFiles as $f) {
        $data = (string) ($f['data'] ?? '');
        if (strpos($data, ',') !== false) {
            $data = explode(',', $data, 2)[1];
        }
        $bin = base64_decode($data, true);
        if ($bin === false || $bin === '') {
            continue;
        }
        $info = @getimagesizefromstring($bin);
        if (!$info || empty($info[0]) || empty($info[1])) {
            continue;
        }

        $alias = 'Im' . $idx++;
        if ($info[2] === IMAGETYPE_JPEG) {
            $channels = (int) ($info['channels'] ?? 3);
            $pdfImages[$alias] = [
                'width'      => (int) $info[0],
                'height'     => (int) $info[1],
                'bpc'        => 8,
                'colorSpace' => $channels === 1 ? 'DeviceGray' : ($channels === 4 ? 'DeviceCMYK' : 'DeviceRGB'),
                'filter'     => 'DCTDecode',
                'data'       => $bin,
                'alpha'      => null,
            ];
        } elseif ($info[2] === IMAGETYPE_PNG) {
            $decoded = sekou_decode_png_for_pdf($bin);
            if ($decoded === null) {
                continue;
            }
            $pdfImages[$alias] = $decoded;
        } else {
            continue;
        }

        $w = $pdfImages[$alias]['width'];
        $h = $pdfImages[$alias]['height'];
        $maxW = 535.0;
        $maxH = 770.0;
        $scale = min($maxW / $w, $maxH / $h);
        $drawW = round($w * $scale, 2);
        $drawH = round($h * $scale, 2);
        $x = round((595.0 - $drawW) / 2, 2);
        $y = round((842.0 - $drawH) / 2, 2);
        $pages[] = "q {$drawW} 0 0 {$drawH} {$x} {$y} cm /{$alias} Do Q\n";
    }

    if (empty($pages)) {
        return null;
    }
    return sekou_pdf_build_document($pages, $pdfImages);
}

// ===== Générateur Word (.docx) pur PHP =====

function sekou_xml_esc(string $s): string {
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function sekou_docx_inline_runs(string $text): string {
    $parts = preg_split('/(\*\*[^*]+\*\*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $xml = '';
    foreach ($parts as $p) {
        if (preg_match('/^\*\*(.+)\*\*$/u', $p, $m)) {
            $xml .= '<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">' . sekou_xml_esc($m[1]) . '</w:t></w:r>';
        } else {
            $xml .= '<w:r><w:t xml:space="preserve">' . sekou_xml_esc($p) . '</w:t></w:r>';
        }
    }
    return $xml !== '' ? $xml : '<w:r><w:t></w:t></w:r>';
}

function sekou_generate_docx_from_markdown(string $markdown): string {
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
    $bodyXml = '';
    $i = 0;
    $total = count($lines);

    while ($i < $total) {
        $trim = trim($lines[$i]);
        if ($trim === '') {
            $i++;
            continue;
        }

        // Tableau Markdown
        if (strpos($trim, '|') === 0 && substr_count($trim, '|') >= 2) {
            $rows = [];
            while ($i < $total && strpos(trim($lines[$i]), '|') === 0) {
                $rTrim = trim($lines[$i]);
                if (preg_match('/^\|[\s:\-\|]+\|?$/', $rTrim)) {
                    $i++;
                    continue;
                }
                $rows[] = array_map('trim', explode('|', trim($rTrim, '|')));
                $i++;
            }
            if (!empty($rows)) {
                $cols = max(array_map('count', $rows));
                $bodyXml .= '<w:tbl><w:tblPr><w:tblBorders>'
                    . '<w:top w:val="single" w:sz="6" w:color="CBD5E1"/>'
                    . '<w:left w:val="single" w:sz="6" w:color="CBD5E1"/>'
                    . '<w:bottom w:val="single" w:sz="6" w:color="CBD5E1"/>'
                    . '<w:right w:val="single" w:sz="6" w:color="CBD5E1"/>'
                    . '<w:insideH w:val="single" w:sz="4" w:color="CBD5E1"/>'
                    . '<w:insideV w:val="single" w:sz="4" w:color="CBD5E1"/>'
                    . '</w:tblBorders></w:tblPr>';
                foreach ($rows as $rIdx => $row) {
                    $row = array_pad($row, $cols, '');
                    $bodyXml .= '<w:tr>';
                    foreach ($row as $cell) {
                        $shade = $rIdx === 0 ? '<w:shd w:val="clear" w:fill="3248C4"/>' : '';
                        $textXml = $rIdx === 0
                            ? '<w:r><w:rPr><w:b/><w:color w:val="FFFFFF"/></w:rPr><w:t xml:space="preserve">' . sekou_xml_esc(str_replace('**', '', $cell)) . '</w:t></w:r>'
                            : sekou_docx_inline_runs($cell);
                        $bodyXml .= '<w:tc><w:tcPr>' . $shade . '</w:tcPr><w:p>' . $textXml . '</w:p></w:tc>';
                    }
                    $bodyXml .= '</w:tr>';
                }
                $bodyXml .= '</w:tbl><w:p/>';
            }
            continue;
        }

        if (preg_match('/^(#{1,3})\s*(.+)$/', $trim, $hm)) {
            $lvl = strlen($hm[1]);
            $sz  = $lvl === 1 ? 32 : ($lvl === 2 ? 26 : 22);
            $bodyXml .= '<w:p><w:pPr><w:spacing w:before="180" w:after="80"/></w:pPr>'
                . '<w:r><w:rPr><w:b/><w:sz w:val="' . $sz . '"/><w:color w:val="' . ($lvl === 1 ? '1E3A8A' : '111827') . '"/></w:rPr>'
                . '<w:t xml:space="preserve">' . sekou_xml_esc(str_replace('**', '', trim($hm[2]))) . '</w:t></w:r></w:p>';
            $i++;
            continue;
        }

        if (preg_match('/^[-*•]\s+(.+)$/', $trim, $bm)) {
            $bodyXml .= '<w:p><w:pPr><w:ind w:left="360"/></w:pPr>'
                . '<w:r><w:t xml:space="preserve">• </w:t></w:r>'
                . sekou_docx_inline_runs($bm[1]) . '</w:p>';
            $i++;
            continue;
        }

        $bodyXml .= '<w:p><w:pPr><w:spacing w:after="100"/></w:pPr>' . sekou_docx_inline_runs($trim) . '</w:p>';
        $i++;
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>';

    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body>' . $bodyXml . '<w:sectPr/></w:body></w:document>';

    return sekou_zip_build([
        '[Content_Types].xml' => $contentTypes,
        '_rels/.rels'         => $rels,
        'word/document.xml'   => $documentXml,
    ]);
}

// ===== Générateur Excel (.xlsx) pur PHP =====

function sekou_index_to_col_letters(int $idx): string {
    $letters = '';
    $n = $idx + 1;
    while ($n > 0) {
        $rem = ($n - 1) % 26;
        $letters = chr(65 + $rem) . $letters;
        $n = intdiv($n - 1, 26);
    }
    return $letters;
}

function sekou_parse_rows_from_text(string $content): array {
    $lines = array_values(array_filter(
        explode("\n", str_replace(["\r\n", "\r"], "\n", $content)),
        fn($l) => trim($l) !== ''
    ));
    $rows = [];
    foreach ($lines as $l) {
        $t = trim($l);
        if (strpos($t, '|') === 0) {
            if (preg_match('/^\|[\s:\-\|]+\|?$/', $t)) continue;
            $rows[] = array_map(fn($c) => trim(str_replace(['**', '__'], '', $c)), explode('|', trim($t, '|')));
        } elseif (strpos($t, ';') !== false || strpos($t, ',') !== false) {
            $sep = substr_count($t, ';') >= substr_count($t, ',') ? ';' : ',';
            $rows[] = str_getcsv($t, $sep);
        } elseif (!preg_match('/^#{1,6}\s/', $t)) {
            $rows[] = [$t];
        }
    }
    return $rows;
}

function sekou_generate_xlsx_from_text(string $content, string $sheetTitle = 'Sekou'): string {
    $rows = sekou_parse_rows_from_text($content);
    if (empty($rows)) {
        $rows = [['Contenu'], [$content]];
    }

    $sheetRowsXml = '';
    foreach ($rows as $rIdx => $row) {
        $rNum = $rIdx + 1;
        $sheetRowsXml .= '<row r="' . $rNum . '">';
        foreach (array_values($row) as $cIdx => $val) {
            $ref = sekou_index_to_col_letters($cIdx) . $rNum;
            $strVal = (string) $val;
            if (is_numeric($strVal) && $strVal !== '' && $strVal[0] !== '0') {
                $sheetRowsXml .= '<c r="' . $ref . '"><v>' . sekou_xml_esc($strVal) . '</v></c>';
            } else {
                $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . sekou_xml_esc($strVal) . '</t></is></c>';
            }
        }
        $sheetRowsXml .= '</row>';
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>';

    $safeSheet = sekou_xml_esc(mb_substr(preg_replace('/[:\\\\\/?*\[\]]/', '', $sheetTitle) ?: 'Sekou', 0, 30));
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $safeSheet . '" sheetId="1" r:id="rId1"/></sheets></workbook>';

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>' . $sheetRowsXml . '</sheetData></worksheet>';

    return sekou_zip_build([
        '[Content_Types].xml'        => $contentTypes,
        '_rels/.rels'                => $rels,
        'xl/_rels/workbook.xml.rels' => $wbRels,
        'xl/workbook.xml'            => $workbook,
        'xl/worksheets/sheet1.xml'   => $worksheet,
    ]);
}

function sekou_build_export_files(string $reply, array $files): array {
    $generated = [];
    $cleanReply = $reply;

    // 1. Blocs [[SEKOU_FILE:nom.ext]]...[[/SEKOU_FILE]]
    if (preg_match_all('/\[\[SEKOU_FILE:([^\]]+)\]\]([\s\S]*?)\[\[\/SEKOU_FILE\]\]/u', $cleanReply, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $rawName = basename(trim($m[1]));
            $rawName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $rawName) ?: 'document.pdf';
            $body    = trim($m[2]);
            $ext     = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            $base    = pathinfo($rawName, PATHINFO_FILENAME) ?: 'document';

            $bin  = null;
            $mime = 'application/octet-stream';
            if ($ext === 'pdf') {
                $bin  = sekou_generate_pdf_from_markdown($body, $base);
                $mime = 'application/pdf';
            } elseif ($ext === 'docx') {
                $bin  = sekou_generate_docx_from_markdown($body);
                $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            } elseif ($ext === 'xlsx') {
                $bin  = sekou_generate_xlsx_from_text($body, $base);
                $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } elseif ($ext === 'csv') {
                $bin  = "\xEF\xBB\xBF" . $body;
                $mime = 'text/csv; charset=utf-8';
            } elseif (in_array($ext, ['txt', 'md', 'json', 'html', 'sql', 'py', 'js', 'php'], true)) {
                $bin  = $body;
                $mime = 'text/plain; charset=utf-8';
            }

            if ($bin !== null && $bin !== '') {
                $generated[] = [
                    'name' => $rawName,
                    'mime' => $mime,
                    'size' => strlen($bin),
                    'data' => base64_encode($bin),
                ];
            }
            $cleanReply = str_replace($m[0], '', $cleanReply);
        }
    }

    // 2. Balise [[SEKOU_EXPORT_IMAGES:nom.pdf]] pour convertir les images jointes en PDF
    if (preg_match_all('/\[\[SEKOU_EXPORT_IMAGES:([^\]]+)\]\]/u', $cleanReply, $imgMatches, PREG_SET_ORDER)) {
        $imageInputs = array_values(array_filter($files, function ($f) {
            $t = strtolower((string) ($f['type'] ?? ''));
            $n = strtolower((string) ($f['name'] ?? ''));
            return strpos($t, 'image/') === 0 || preg_match('/\.(png|jpe?g)$/', $n) === 1;
        }));
        foreach ($imgMatches as $m) {
            $rawName = basename(trim($m[1]));
            $rawName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $rawName) ?: 'images.pdf';
            if (strtolower(pathinfo($rawName, PATHINFO_EXTENSION)) !== 'pdf') {
                $rawName .= '.pdf';
            }
            if (!empty($imageInputs)) {
                $pdfBin = sekou_generate_pdf_from_images($imageInputs);
                if ($pdfBin !== null) {
                    $generated[] = [
                        'name' => $rawName,
                        'mime' => 'application/pdf',
                        'size' => strlen($pdfBin),
                        'data' => base64_encode($pdfBin),
                    ];
                }
            }
            $cleanReply = str_replace($m[0], '', $cleanReply);
        }
    }

    return [trim($cleanReply), $generated];
}
