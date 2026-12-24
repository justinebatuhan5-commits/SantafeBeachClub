<div class="container">
        <div class="card">
            <div class="header">
                <h1><?= $success_message ? ($tracking ? 'Request submitted' : 'Booking cancelled') : 'Review your booking' ?></h1>
            </div>
            <div class="body">
                <?php if ($error_message): ?>
                    <div role="alert" class="alert error"><?= htmlspecialchars($error_message) ?></div>
                <?php endif; ?>
                <?php if ($success_message): ?>
                    <div class="success-message">
                        <p><?= htmlspecialchars($success_message) ?></p>
                        <div class="reference-box">
                            <div class="label">Booking reference</div>
                            <div class="value"><?= htmlspecialchars($submitted_ref) ?></div>
                        </div>
                        <?php if ($tracking): ?>
                            <a href="my_booking#refund" class="btn btn-primary">Track refund</a>
                        <?php else: ?>
                            <a href="my_booking" class="btn btn-primary">Manage Booking</a>
                        <?php endif; ?>
                    </div>
                <?php elseif ($booking): ?>
                    <form method="POST">
                        <?= csrf_field() ?>
                        <input type="hidden" name="review_id" value="<?= htmlspecialchars($review_id) ?>">
                        <div class="info-box">
                            <div class="info-row">
                                <span class="info-label">Accommodation</span>
                                <span class="info-value"><?php echo htmlspecialchars((string)($booking['accommodation_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Check-in Date</span>
                                <span class="info-value"><?php echo date('M j, Y', strtotime((string)($booking['check_in'] ?? 'now'))); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Check-out Date</span>
                                <span class="info-value"><?php echo date('M j, Y', strtotime((string)($booking['check_out'] ?? 'now'))); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Booking Reference</span>
                                <span class="info-value" style="font-family: 'Courier New', monospace;">REF-<?php echo str_pad((string)($booking['id'] ?? ''), 3, '0', STR_PAD_LEFT); ?></span>
                            </div>
                            <?php if (!empty($refund_breakdown)): ?>
                            <?php foreach ($refund_breakdown['payments'] as $payment): ?>
                                <div class="info-row">
                                    <span class="info-label"><?= $payment['status'] === 'verified' ? 'Verified' : 'Refunded' ?> · <?= htmlspecialchars($payment['payment_method']) ?></span>
                                    <span class="info-value">₱ <?= number_format($payment['amount'], 2) ?></span>
                                </div>
                            <?php endforeach; ?>
                            <?php foreach (['total_paid' => 'Total paid', 'previously_refunded' => 'Already refunded', 'refund_fee' => 'Deductions', 'eligible_refund' => 'Estimated refund'] as $key => $label): ?>
                                <div class="info-row">
                                    <span class="info-label"><?= $label ?></span>
                                    <strong class="info-value">₱ <?= number_format($refund_breakdown[$key], 2) ?></strong>
                                </div>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <div class="policy-info">
                            <strong><?= htmlspecialchars($refund_breakdown['policy']['policy_name']) ?></strong>
                            <p>Cancellation deadline <?= htmlspecialchars($refund_breakdown['policy']['deadline_formatted']) ?> (Manila time).</p>
                            <?php if ($active): ?>
                                <p>A refund request is already in progress. Contact the front desk for any booking changes.</p>
                            <?php elseif (!$review['cancel'] && $booking['status'] !== 'Cancelled'): ?>
                                <p>Online cancellation and refund requests are unavailable for this stay.</p>
                            <?php elseif ($refund_breakdown['policy']['is_expired']): ?>
                                <p>The deadline has passed. No refund is available. Contact the front desk for help.</p>
                            <?php else: ?>
                                <?php if ($review['cancel']): ?>
                                    <p><strong>Confirming cancels your room immediately.</strong> This cannot be undone.</p>
                                <?php else: ?>
                                    <p>Your room is already cancelled.</p>
                                <?php endif; ?>
                                <?php if ($review['refund']): ?>
                                    <p>Staff must review and approve your request before any money is sent.</p>
                                <?php elseif (!$refund_breakdown['eligible_refund_centavos']): ?>
                                    <p>No verified payment remains to refund. No refund request will be submitted.</p>
                                <?php else: ?>
                                    <p>Refund methods are temporarily unavailable. No request will be submitted. Contact the front desk or request your refund later.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($tracking): ?>
                            <a class="btn btn-primary" href="my_booking#refund">Track refund</a>
                        <?php endif; ?>
                        <?php if ($review['allowed']): ?>
                        <div class="form-group">
                            <label for="reason">Reason for <?= $review['cancel'] ? 'cancellation' : 'your refund request' ?> (required)</label>
                            <textarea id="reason" name="reason" required maxlength="255"><?= htmlspecialchars($reason) ?></textarea>
                            <div class="char-count"><span id="charCount">0</span> / 255 characters</div>
                        </div>
                        <?php if ($review['refund']): ?>
                        <div class="form-group">
                            <label for="preferredRefundMethod">Expected refund method</label>
                            <select id="preferredRefundMethod" name="preferred_refund_method" style="width:100%;padding:12px;border:1px solid #d7dde7;border-radius:8px;font-size:14px;background:#fff" <?php echo !$hasAvailableRefundMethod ? 'disabled' : ''; ?>>
                                <option value="original_source" <?php echo !$originalRefundAvailable ? 'disabled' : ''; ?>>Return to original payment method<?php echo !$originalRefundAvailable ? ' (temporarily unavailable)' : ''; ?></option>
                                <?php if ($refund_preference_ready && $manualGcashAllowed): ?>
                                <option value="manual_gcash" <?php echo !$manualRefundAvailable ? 'disabled' : ''; ?> <?php echo !$originalRefundAvailable && $manualRefundAvailable ? 'selected' : ''; ?>>Receive through GCash<?php echo !$manualRefundAvailable ? ' (temporarily unavailable)' : ''; ?></option>
                                <?php endif; ?>
                            </select>
                            <small style="display:block;margin-top:6px;color:<?php echo $hasAvailableRefundMethod ? '#64748b' : '#991b1b'; ?>"><?php echo $hasAvailableRefundMethod ? 'Your selection is a preference. Management makes the final choice based on the original payment channel.' : 'No eligible refund method is currently available. Please contact the resort.'; ?></small>
                        </div>

                        <?php endif; ?>
                        <div class="button-group">
                            <a href="my_booking" class="btn btn-secondary">Go back</a>
                            <button type="submit" class="btn btn-primary">
                                <?= $review['cancel'] ? ($review['refund'] ? 'Cancel booking &amp; request refund' : 'Cancel booking') : 'Request refund' ?>
                            </button>
                        </div>
                        <?php else: ?>
                            <a href="my_booking" class="btn btn-secondary">Manage Booking</a>
                        <?php endif; ?>
                    </form>
                <?php else: ?>
                    <div style="text-align: center; padding: 20px 0;">
                        <a href="my_booking" class="btn btn-secondary">Manage Booking</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
