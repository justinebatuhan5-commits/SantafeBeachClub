<?php
require_once __DIR__ . '/tcpdf/qrcode.php';

/** Encode booking passes locally. The payload contains a private check-in token. */
final class QRcode
{
    public static function pngBytes(string $text, int $level = QR_ECLEVEL_H, int $size = 6, int $margin = 4): string
    {
        $encoder = new SantaFe\Tcpdf\QRcode($text, ['L','M','Q','H'][$level] ?? 'H');
        $matrix = $encoder->getBarcodeArray();
        if (empty($matrix['bcode'])) {
            throw new RuntimeException('Could not encode check-in pass.');
        }
        $side = ($matrix['num_rows'] + 2 * $margin) * $size;
        $image = imagecreate($side, $side);
        imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 0, 0, 0);
        foreach ($matrix['bcode'] as $y => $row) {
            foreach ($row as $x => $dark) {
                if (!$dark) continue;
                $left = ($x + $margin) * $size;
                $top = ($y + $margin) * $size;
                imagefilledrectangle($image, $left, $top, $left + $size - 1, $top + $size - 1, $ink);
            }
        }
        ob_start();
        try {
            if (!imagepng($image)) throw new RuntimeException('Could not render check-in pass.');
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
