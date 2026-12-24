<?php
if (!function_exists('sfbc_resolve_room_photo')) {
    function sfbc_resolve_room_photo(?string $raw_path, string $fallback_rel): string {
        $frontend_dir = dirname(__DIR__, 2) . '/frontend';
        $raw = trim((string) $raw_path);
        if ($raw === '') {
            return $fallback_rel;
        }
        $norm_slash = str_replace('\\', '/', $raw);
        if (basename($norm_slash) === 'hero_beach.png') {
            return $fallback_rel;
        }
        if (function_exists('is_remote_image') && is_remote_image($raw)) {
            return function_exists('get_image_url') ? get_image_url($raw, $fallback_rel) : $raw;
        }
        $rel = ltrim((string) preg_replace('#^(?:\.\./)+#', '', $norm_slash), '/');
        if (strpos($rel, 'frontend/') === 0) {
            $rel = substr($rel, strlen('frontend/'));
        }
        if ($rel !== '' && is_file($frontend_dir . '/' . $rel)) {
            return $rel;
        }
        if ($rel !== '' && strpos($rel, 'assets/') !== 0 && is_file($frontend_dir . '/assets/' . $rel)) {
            return 'assets/' . $rel;
        }
        if (function_exists('get_image_url')) {
            $resolved = get_image_url($raw, $fallback_rel);
            if (function_exists('is_remote_image') && is_remote_image($resolved)) {
                return $resolved;
            }
            $resolved_rel = ltrim(str_replace('\\', '/', $resolved), '/');
            if ($resolved_rel !== '' && is_file($frontend_dir . '/' . $resolved_rel)) {
                return $resolved_rel;
            }
        }
        return $fallback_rel;
    }
}

if (!function_exists('sfbc_pick_valid_room_photos')) {
    function sfbc_pick_valid_room_photos(array $raw_list, array $fallback_list): array {
        $valid = [];
        foreach ($raw_list as $item) {
            $resolved = sfbc_resolve_room_photo((string) $item, '');
            if ($resolved !== '' && !in_array($resolved, $valid, true)) {
                $valid[] = $resolved;
            }
        }
        if (!empty($valid)) {
            return $valid;
        }
        $fallback_valid = [];
        foreach ($fallback_list as $fb) {
            $resolved = sfbc_resolve_room_photo((string) $fb, '');
            if ($resolved !== '' && !in_array($resolved, $fallback_valid, true)) {
                $fallback_valid[] = $resolved;
            }
        }
        return !empty($fallback_valid) ? $fallback_valid : ['assets/hero-slide-4-hd.png'];
    }
}

function sfbc_room_fallback_galleries(): array
{
    return [
        'beachview_duplex' => [
            'assets/rooms/beachview_duplex/beachview_duplex_6a6ff822ca283.png',
            'assets/hero-slide-4-hd.png',
            'assets/hero-slide-5-hd.webp',
        ],
        'seaview_duplex' => [
            'assets/hero-slide-5-hd.webp',
            'assets/hero-slide-4-hd.png',
            'assets/images/resort_bg2.jpg',
        ],
        'beach_villa' => [
            'assets/hero-slide-6-hd.webp',
            'assets/hero-slide-7-hd.webp',
            'assets/images/resort_bg1.jpg',
        ],
        'standard_room' => [
            'assets/rooms/standard_room/standard_room_6a6ffef28bdfb.png',
            'assets/rooms/standard_room/standard_room_6a70022b6a0f4.png',
            'assets/rooms/standard_room/standard_room_6a70022d45a85.png',
            'assets/rooms/standard_room/standard_room_6a70022f5e234.png',
        ],
        'standard_king' => [
            'assets/rooms/standard/standard-room-2.png',
            'assets/rooms/standard/standard-room-3.png',
            'assets/rooms/standard/standard-room-4.png',
            'assets/rooms/standard/standard-room-5.png',
        ],
        'cottage' => [
            'assets/images/resort_bg1.jpg',
            'assets/images/resort_bg2.jpg',
            'assets/hero-slide-4-hd.png',
        ],
        'villa' => [
            'assets/hero-slide-7-hd.webp',
            'assets/hero-slide-6-hd.webp',
            'assets/images/resort_bg3.jpg',
        ],
    ];
}
