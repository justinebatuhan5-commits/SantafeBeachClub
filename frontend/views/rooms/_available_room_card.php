<?php
$label         = $type_labels[$type_key]           ?? ucfirst(str_replace('_', ' ', $type_key));
$desc          = $type_descriptions[$type_key]     ?? '';
$long_desc     = $type_long_descriptions[$type_key] ?? $desc;
$bed           = $type_beds[$type_key]             ?? '1 bed';
$photo         = $type_photos[$type_key]           ?? 'assets/hero-slide-4-hd.png';
$modal_photos  = $type_modal_photos[$type_key]     ?? [$photo];
$amenities     = $type_amenities[$type_key]        ?? [];
$has_breakfast = !empty($breakfast_included_types[$type_key]);
$extra_rate    = $extra_person_rates[$type_key]    ?? 0;
$avail_count   = count($type_rooms);
$sample_room   = $type_rooms[0];
$price         = $sample_room['price_per_night'];
$capacity      = $sample_room['capacity'];
$type_id       = 'room-' . str_replace('_', '-', $type_key);
$book_url      = 'book?' . http_build_query([
    'checkin'   => $filter_checkin,
    'checkout'  => $filter_checkout,
    'guests'    => max(1, $filter_guests),
    'room_type' => $type_key,
]);
$photo_count   = count($modal_photos);
?>
<article class="stay-option rate-card stay-option--glass" id="<?= htmlspecialchars($type_id, ENT_QUOTES) ?>">
    <div class="stay-glass-stage">
        <button type="button" class="stay-image stay-glass-backdrop rate-photo-clickable"
                aria-label="View photos and details for <?= htmlspecialchars($label, ENT_QUOTES) ?>"
                data-room-name="<?php echo htmlspecialchars($label, ENT_QUOTES); ?>"
                data-room-bed="<?php echo htmlspecialchars($bed, ENT_QUOTES); ?>"
                data-room-desc="<?php echo htmlspecialchars($long_desc, ENT_QUOTES); ?>"
                data-room-photos="<?php echo htmlspecialchars(json_encode($modal_photos), ENT_QUOTES); ?>"
                data-room-amenities="<?php echo htmlspecialchars(json_encode($amenities), ENT_QUOTES); ?>"
                onclick="openRoomModal(this)">
            <img src="<?= htmlspecialchars($photo, ENT_QUOTES) ?>" alt="" loading="lazy">
        </button>

        <div class="stay-glass-top">
            <span class="stay-stock<?= $avail_count === 1 ? ' is-low' : '' ?>">
                <span class="stay-stock-dot" aria-hidden="true"></span>
                <?= $avail_count === 1 ? 'Only 1 left' : $avail_count . ' available' ?>
            </span>
            <div class="stay-glass-top-right">
                <span class="stay-capacity">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2 20v-1a7 5 0 0 1 14 0v1M16 5a3.5 3.5 0 0 1 0 7m2 3q4 1 4 5"/></svg>
                    Up to <?= (int)$capacity ?>
                </span>
                <button type="button" class="stay-gallery rate-photo-clickable"
                        aria-label="View <?= (int)$photo_count ?> photos and details for <?= htmlspecialchars($label, ENT_QUOTES) ?>"
                        data-room-name="<?php echo htmlspecialchars($label, ENT_QUOTES); ?>"
                        data-room-bed="<?php echo htmlspecialchars($bed, ENT_QUOTES); ?>"
                        data-room-desc="<?php echo htmlspecialchars($long_desc, ENT_QUOTES); ?>"
                        data-room-photos="<?php echo htmlspecialchars(json_encode($modal_photos), ENT_QUOTES); ?>"
                        data-room-amenities="<?php echo htmlspecialchars(json_encode($amenities), ENT_QUOTES); ?>"
                        onclick="openRoomModal(this)">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                    <span><?= $photo_count > 1 ? (int)$photo_count . ' Photos' : 'Photos &amp; details' ?></span>
                </button>
            </div>
        </div>

        <div class="stay-content">
            <div class="stay-card-head">
                <?php if ($has_breakfast): ?>
                <span class="stay-eyebrow stay-eyebrow--breakfast">Breakfast included</span>
                <?php endif; ?>
                <h3><?= htmlspecialchars($label) ?></h3>
            </div>
            <ul class="stay-facts">
                <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 19V6m0 10h20v3M2 13h7V9H2m7 4h13v-2a3 3 0 0 0-3-3H9v5"/></svg><?= htmlspecialchars($bed) ?></li>
                <?php if (!$has_breakfast): ?>
                <li><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 8h14v6a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5ZM17 9h2a3 3 0 0 1 0 6h-2M6 3v2m4-2v2m4-2v2"/></svg>Room only</li>
                <?php endif; ?>
                <?php if ((float)$extra_rate > 0): ?>
                <li><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2M20 6v6m-3-3h6"/></svg>Extra guest &middot; &#8369;<?= number_format($extra_rate) ?></li>
                <?php endif; ?>
            </ul>

            <div class="stay-footer">
                <div class="stay-cost">
                    <span class="stay-price-wrap"><span class="stay-price-prefix">From</span> <strong>&#8369;<?= number_format($price, (float)$price == (int)$price ? 0 : 2) ?></strong> <span class="stay-price-unit">/ night</span></span>
                </div>
                <div class="stay-actions">
                    <div class="rate-selector-row">
                        <select class="rate-room-select" aria-label="Choose a room number for <?= htmlspecialchars($label, ENT_QUOTES) ?>"
                                data-type="<?php echo htmlspecialchars($type_key); ?>"
                                data-label="<?php echo htmlspecialchars($label); ?>"
                                data-price="<?php echo $price; ?>"
                                data-extra-price="<?php echo $extra_rate; ?>"
                                data-nights="<?php echo $nights; ?>"
                                data-base-book-url="<?php echo htmlspecialchars($book_url); ?>"
                                data-book-url="<?php echo htmlspecialchars($book_url); ?>"
                                onchange="roomSelectChanged(this)">
                            <option value="">Choose room</option>
                            <?php foreach ($rooms_by_type[$type_key] as $room_unit):
                                $unit_avail = (int)$room_unit['active_bookings'] === 0 && in_array(strtolower((string)$room_unit['status']), ['ready', 'available'], true);
                                $unit_label = 'Room ' . $room_unit['room_number'];
                                if ($room_unit['status'] === 'maintenance') {
                                    $unit_label .= ' - Under Maintenance';
                                } elseif ($room_unit['status'] === 'occupied') {
                                    $unit_label .= ' - Occupied';
                                } elseif (!$unit_avail) {
                                    $unit_label .= ' - Booked';
                                }
                            ?>
                            <option value="<?php echo $room_unit['id']; ?>"
                                    data-price="<?= (float)$room_unit['price_per_night'] ?>"
                                    data-room-number="<?php echo htmlspecialchars($room_unit['room_number']); ?>"
                                    <?php echo $unit_avail ? '' : 'disabled'; ?>>
                                <?php echo htmlspecialchars($unit_label); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <svg aria-hidden="true" class="select-chevron" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                    </div>
                    <?php if ($avail_count >= 1): ?>
                    <button type="button" class="rate-quick-select" onclick="quickSelectRoom(this)" title="Select first available room" aria-label="Select first available <?= htmlspecialchars($label, ENT_QUOTES) ?>">
                        <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                        <span class="rate-quick-select-text">Quick pick</span>
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="rate-extra-status" id="extra-status-<?php echo htmlspecialchars($type_key); ?>" style="display:none;"></div>
            <button class="rate-extra-persons" type="button" aria-expanded="false" aria-controls="extra-panel-<?= htmlspecialchars($type_key) ?>" data-type="<?php echo htmlspecialchars($type_key); ?>" onclick="toggleExtraPersons(this)">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="23" y1="11" x2="17" y2="11"/><line x1="20" y1="8" x2="20" y2="14"/></svg>
                <span class="rate-extra-persons-label">Add extra guests</span>
                <svg class="extra-chevron" xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 15 12 9 6 15"/></svg>
            </button>
        </div>
    </div>

    <div class="rate-extra-panel" id="extra-panel-<?php echo htmlspecialchars($type_key); ?>">
        <p class="rate-extra-note">Children aged 0 to 3 stay free when sharing existing beds.</p>
        <div class="rate-extra-card">
            <div class="rate-extra-rows" id="extra-rows-<?php echo htmlspecialchars($type_key); ?>"></div>
            <div class="rate-extra-breakdown" id="extra-breakdown-<?php echo htmlspecialchars($type_key); ?>"></div>
            <div class="rate-extra-total">
                <span>Total</span>
                <span id="extra-total-<?php echo htmlspecialchars($type_key); ?>">-</span>
            </div>
        </div>
    </div>
</article>
