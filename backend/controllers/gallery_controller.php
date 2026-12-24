<?php
/**
 * Controller for frontend/gallery.php
 */

function sfbc_handle_gallery_page(mysqli $conn): array
{
    header('Cache-Control: no-store');

    $photosRes = $conn->query("SELECT id, file_name, created_at FROM gallery ORDER BY created_at DESC");
    $photoItems = $photosRes ? $photosRes->fetch_all(MYSQLI_ASSOC) : [];
    $photoTotal = count($photoItems);

    $countLabel = $photoTotal === 1 ? '1 photo' : ($photoTotal . ' photos');

    return compact('photoItems', 'photoTotal', 'countLabel');
}
