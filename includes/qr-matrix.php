<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Self-Contained Pure-PHP ISO/IEC 18004 QR Code Generator
 * Zero external APIs or dependencies (Versions 1–8, ECC Level M, Byte Mode).
 * Generates real, scannable QR SVGs for opaque PFG27.<nonce>.<sig> check-in tokens.
 */

if (!function_exists('pfgQrGfInit')) {
    function pfgQrGfInit(): array
    {
        static $tables = null;
        if ($tables !== null) {
            return $tables;
        }
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11d;
            }
        }
        for ($j = 255; $j < 512; $j++) {
            $exp[$j] = $exp[$j - 255];
        }
        return $tables = ['exp' => $exp, 'log' => $log];
    }
}

if (!function_exists('pfgQrRsEncode')) {
    function pfgQrRsEncode(array $dataBytes, int $ecLen): array
    {
        $gf = pfgQrGfInit();
        $exp = $gf['exp'];
        $log = $gf['log'];

        $mul = static function (int $a, int $b) use ($exp, $log): int {
            return ($a === 0 || $b === 0) ? 0 : $exp[$log[$a] + $log[$b]];
        };

        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            $root = $exp[$i];
            for ($j = 0; $j < count($gen); $j++) {
                $next[$j] ^= $gen[$j];
                $next[$j + 1] ^= $mul($gen[$j], $root);
            }
            $gen = $next;
        }

        $rem = array_fill(0, $ecLen, 0);
        foreach ($dataBytes as $byte) {
            $factor = $byte ^ $rem[0];
            array_shift($rem);
            $rem[] = 0;
            if ($factor !== 0) {
                for ($j = 0; $j < $ecLen; $j++) {
                    $rem[$j] ^= $mul($gen[$j + 1], $factor);
                }
            }
        }
        return $rem;
    }
}

if (!function_exists('pfgEncodeQrMatrix')) {
    /**
     * Encodes a UTF-8 string into an ISO/IEC 18004 QR boolean matrix (ECC Level M, Versions 1–8).
     */
    function pfgEncodeQrMatrix(string $text): array
    {
        // [totalCodewords, ecPerBlock, g1Blocks, g1Data, g2Blocks, g2Data]
        $versionTable = [
            1 => [26, 10, 1, 16, 0, 0],
            2 => [44, 16, 1, 28, 0, 0],
            3 => [70, 26, 1, 44, 0, 0],
            4 => [100, 18, 2, 32, 0, 0],
            5 => [134, 24, 2, 43, 0, 0],
            6 => [172, 16, 4, 27, 0, 0],
            7 => [196, 18, 4, 31, 0, 0],
            8 => [242, 22, 2, 38, 2, 39],
        ];
        $alignCoords = [
            1 => [],
            2 => [6, 18],
            3 => [6, 22],
            4 => [6, 26],
            5 => [6, 30],
            6 => [6, 34],
            7 => [6, 22, 38],
            8 => [6, 24, 42],
        ];

        $bytes = array_values(unpack('C*', $text) ?: []);
        $byteLen = count($bytes);

        $version = 0;
        foreach ($versionTable as $v => $spec) {
            $dataCap = $spec[2] * $spec[3] + $spec[4] * $spec[5];
            // Byte mode overhead: 4-bit mode + 8-bit length = 12 bits (<= 2 bytes)
            if ($byteLen <= $dataCap - 2) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new InvalidArgumentException('QR payload exceeds supported length (150 bytes).');
        }

        $spec = $versionTable[$version];
        $ecPerBlock = $spec[1];
        $g1Blocks = $spec[2];
        $g1Data = $spec[3];
        $g2Blocks = $spec[4];
        $g2Data = $spec[5];
        $totalDataCw = $g1Blocks * $g1Data + $g2Blocks * $g2Data;

        // Build bitstream: Mode 0100 (Byte) + 8-bit count + payload bytes + terminator + padding
        $bits = [];
        $pushBits = static function (int $val, int $len) use (&$bits): void {
            for ($i = $len - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $pushBits(0b0100, 4);
        $pushBits($byteLen, 8);
        foreach ($bytes as $b) {
            $pushBits($b, 8);
        }
        $maxBits = $totalDataCw * 8;
        $termLen = min(4, $maxBits - count($bits));
        for ($i = 0; $i < $termLen; $i++) {
            $bits[] = 0;
        }
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $dataCw = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $val = 0;
            for ($j = 0; $j < 8; $j++) {
                $val = ($val << 1) | $bits[$i + $j];
            }
            $dataCw[] = $val;
        }
        $padBytes = [0xEC, 0x11];
        $padIdx = 0;
        while (count($dataCw) < $totalDataCw) {
            $dataCw[] = $padBytes[$padIdx % 2];
            $padIdx++;
        }

        // Split blocks & compute RS ECC
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        for ($b = 0; $b < $g1Blocks; $b++) {
            $blk = array_slice($dataCw, $offset, $g1Data);
            $offset += $g1Data;
            $dataBlocks[] = $blk;
            $ecBlocks[] = pfgQrRsEncode($blk, $ecPerBlock);
        }
        for ($b = 0; $b < $g2Blocks; $b++) {
            $blk = array_slice($dataCw, $offset, $g2Data);
            $offset += $g2Data;
            $dataBlocks[] = $blk;
            $ecBlocks[] = pfgQrRsEncode($blk, $ecPerBlock);
        }

        // Interleave codewords
        $codewords = [];
        $maxDataLen = max($g1Data, $g2Data);
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($dataBlocks as $blk) {
                if ($i < count($blk)) {
                    $codewords[] = $blk[$i];
                }
            }
        }
        for ($i = 0; $i < $ecPerBlock; $i++) {
            foreach ($ecBlocks as $ec) {
                if ($i < count($ec)) {
                    $codewords[] = $ec[$i];
                }
            }
        }

        $size = $version * 4 + 17;
        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $isFunc = array_fill(0, $size, array_fill(0, $size, false));

        $setFunc = static function (int $r, int $c, bool $dark) use (&$modules, &$isFunc, $size): void {
            if ($r >= 0 && $r < $size && $c >= 0 && $c < $size) {
                $modules[$r][$c] = $dark;
                $isFunc[$r][$c] = true;
            }
        };

        // Finder patterns + separators
        $drawFinder = static function (int $cr, int $cc) use ($setFunc): void {
            for ($dr = -4; $dr <= 4; $dr++) {
                for ($dc = -4; $dc <= 4; $dc++) {
                    $dist = max(abs($dr), abs($dc));
                    $dark = ($dist !== 2 && $dist !== 4);
                    $setFunc($cr + $dr, $cc + $dc, $dark);
                }
            }
        };
        $drawFinder(3, 3);
        $drawFinder(3, $size - 4);
        $drawFinder($size - 4, 3);

        // Timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $setFunc(6, $i, $i % 2 === 0);
            $setFunc($i, 6, $i % 2 === 0);
        }

        // Alignment patterns
        $coords = $alignCoords[$version];
        $nCoords = count($coords);
        for ($i = 0; $i < $nCoords; $i++) {
            for ($j = 0; $j < $nCoords; $j++) {
                $ar = $coords[$i];
                $ac = $coords[$j];
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $nCoords - 1) || ($i === $nCoords - 1 && $j === 0)) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $dist = max(abs($dr), abs($dc));
                        $setFunc($ar + $dr, $ac + $dc, $dist !== 1);
                    }
                }
            }
        }

        // Reserve format info areas & dark module
        for ($i = 0; $i <= 8; $i++) {
            if (!$isFunc[8][$i]) $setFunc(8, $i, false);
            if (!$isFunc[$i][8]) $setFunc($i, 8, false);
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $setFunc(8, $i, false);
            $setFunc($i, 8, false);
        }
        $setFunc($size - 8, 8, true);

        // Version info (Version >= 7)
        if ($version >= 7) {
            $remV = $version;
            for ($i = 0; $i < 12; $i++) {
                $remV = ($remV << 1) ^ ((($remV >> 11) & 1) ? 0x1F25 : 0);
            }
            $vBits = ($version << 12) | $remV;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($vBits >> $i) & 1) === 1;
                $a = $size - 11 + ($i % 3);
                $b = intdiv($i, 3);
                $setFunc($a, $b, $bit);
                $setFunc($b, $a, $bit);
            }
        }

        // Place unmasked data bits in upward/downward zigzag
        $bitIdx = 0;
        $totalBits = count($codewords) * 8;
        $upward = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                $r = $upward ? ($size - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $c = $right - $j;
                    if (!$isFunc[$r][$c]) {
                        $dark = false;
                        if ($bitIdx < $totalBits) {
                            $dark = (($codewords[$bitIdx >> 3] >> (7 - ($bitIdx & 7))) & 1) === 1;
                            $bitIdx++;
                        }
                        $modules[$r][$c] = $dark;
                    }
                }
            }
            $upward = !$upward;
        }

        // ISO/IEC 18004 8-mask evaluation (Masks 0–7) to guarantee optimal camera & ZXing readability
        $maskCond = static function (int $mask, int $r, int $c): bool {
            return match ($mask) {
                0 => (($r + $c) % 2) === 0,
                1 => ($r % 2) === 0,
                2 => ($c % 3) === 0,
                3 => (($r + $c) % 3) === 0,
                4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
                5 => ((($r * $c) % 2) + (($r * $c) % 3)) === 0,
                6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                default => false,
            };
        };

        $applyFormatBits = static function (array &$grid, int $mask) use ($size): void {
            // ECC Level M = 00 in QR format indicator
            $fmtData = (0b00 << 3) | ($mask & 0x7);
            $remF = $fmtData;
            for ($i = 0; $i < 10; $i++) {
                $remF = ($remF << 1) ^ ((($remF >> 9) & 1) ? 0x537 : 0);
            }
            $fmtBits = (($fmtData << 10) | $remF) ^ 0x5412;

            for ($idx = 0; $idx < 15; $idx++) {
                $mod = (($fmtBits >> $idx) & 1) === 1;
                // Vertical copy
                if ($idx < 6) {
                    $grid[$idx][8] = $mod;
                } elseif ($idx < 8) {
                    $grid[$idx + 1][8] = $mod;
                } else {
                    $grid[$size - 15 + $idx][8] = $mod;
                }
                // Horizontal copy
                if ($idx < 8) {
                    $grid[8][$size - 1 - $idx] = $mod;
                } elseif ($idx < 9) {
                    $grid[8][15 - $idx] = $mod;
                } else {
                    $grid[8][14 - $idx] = $mod;
                }
            }
            $grid[$size - 8][8] = true;
        };

        $computePenalty = static function (array $m) use ($size): int {
            $pen = 0;
            // Rule 1: 5+ consecutive same-color modules in rows and columns
            for ($r = 0; $r < $size; $r++) {
                $run = 1;
                for ($c = 1; $c < $size; $c++) {
                    if ($m[$r][$c] === $m[$r][$c - 1]) {
                        $run++;
                    } else {
                        if ($run >= 5) $pen += 3 + ($run - 5);
                        $run = 1;
                    }
                }
                if ($run >= 5) $pen += 3 + ($run - 5);
            }
            for ($c = 0; $c < $size; $c++) {
                $run = 1;
                for ($r = 1; $r < $size; $r++) {
                    if ($m[$r][$c] === $m[$r - 1][$c]) {
                        $run++;
                    } else {
                        if ($run >= 5) $pen += 3 + ($run - 5);
                        $run = 1;
                    }
                }
                if ($run >= 5) $pen += 3 + ($run - 5);
            }
            // Rule 2: 2x2 blocks of same color
            for ($r = 0; $r < $size - 1; $r++) {
                for ($c = 0; $c < $size - 1; $c++) {
                    $v = $m[$r][$c];
                    if ($v === $m[$r][$c + 1] && $v === $m[$r + 1][$c] && $v === $m[$r + 1][$c + 1]) {
                        $pen += 3;
                    }
                }
            }
            // Rule 3: Finder-like 1:1:3:1:1 patterns (0x5D0 or 0x05D in 11-bit sliding window)
            for ($r = 0; $r < $size; $r++) {
                $bits = 0;
                for ($c = 0; $c < $size; $c++) {
                    $bits = (($bits << 1) | ($m[$r][$c] ? 1 : 0)) & 0x7FF;
                    if ($c >= 10 && ($bits === 0x5D0 || $bits === 0x05D)) {
                        $pen += 40;
                    }
                }
            }
            for ($c = 0; $c < $size; $c++) {
                $bits = 0;
                for ($r = 0; $r < $size; $r++) {
                    $bits = (($bits << 1) | ($m[$r][$c] ? 1 : 0)) & 0x7FF;
                    if ($r >= 10 && ($bits === 0x5D0 || $bits === 0x05D)) {
                        $pen += 40;
                    }
                }
            }
            // Rule 4: Dark/light balance deviation from 50%
            $darkCnt = 0;
            for ($r = 0; $r < $size; $r++) {
                for ($c = 0; $c < $size; $c++) {
                    if ($m[$r][$c]) $darkCnt++;
                }
            }
            $totalMods = $size * $size;
            $k = (int)floor(abs($darkCnt * 20 - $totalMods * 10) / $totalMods);
            $pen += $k * 10;
            return $pen;
        };

        $bestModules = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $cand = $modules;
            for ($r = 0; $r < $size; $r++) {
                for ($c = 0; $c < $size; $c++) {
                    if (!$isFunc[$r][$c] && $maskCond($mask, $r, $c)) {
                        $cand[$r][$c] = !$cand[$r][$c];
                    }
                }
            }
            $applyFormatBits($cand, $mask);
            $p = $computePenalty($cand);
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $bestModules = $cand;
            }
        }

        return $bestModules ?? $modules;
    }
}

if (!function_exists('pfgGenerateQrSvg')) {
    /**
     * Renders a crisp, ISO/IEC 18004 scannable inline SVG QR code with quiet zone.
     */
    function pfgGenerateQrSvg(string $payload, int $pixelSize = 220, string $fg = '#17151C', string $bg = '#FFFFFF'): string
    {
        $matrix = pfgEncodeQrMatrix($payload);
        $count = count($matrix);
        $quiet = 4;
        $total = $count + $quiet * 2;
        $paths = [];
        for ($r = 0; $r < $count; $r++) {
            for ($c = 0; $c < $count; $c++) {
                if ($matrix[$r][$c]) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $paths[] = "M{$x},{$y}h1v1h-1z";
                }
            }
        }
        $d = implode('', $paths);
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" width="' . $pixelSize . '" height="' . $pixelSize . '" shape-rendering="crispEdges" role="img" aria-label="Event-day check-in QR pass">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="' . htmlspecialchars($bg, ENT_QUOTES, 'UTF-8') . '"/>'
            . '<path d="' . $d . '" fill="' . htmlspecialchars($fg, ENT_QUOTES, 'UTF-8') . '"/>'
            . '</svg>';
    }
}
