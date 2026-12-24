<?php
$manual_refund_ready = $pageData['manualRefundReady'];
$is_admin_user       = $pageData['isAdminUser'];
$filter_status       = $pageData['filterStatus'];
$search_query        = (string)($pageData['searchQuery'] ?? '');
$date_from           = (string)($pageData['dateFrom'] ?? '');
$date_to             = (string)($pageData['dateTo'] ?? '');
$valid_statuses      = $pageData['validStatuses'];
$tab_labels          = $pageData['tabLabels'];
$status_counts       = $pageData['statusCounts'];
$refunds             = $pageData['refunds'];
$refund_methods      = $pageData['refundMethods'];
?>

<?php if (!$manual_refund_ready): ?>
<div class="reception-refund-tools" style="border-color:#f59e0b;background:#fffbeb">
    <div><strong>Refund database update required</strong><span>The dashboard remains available, but secure manual GCash refunds are disabled until migration <code>202609260001_manual_refund_workflow</code> is run on the production database.</span></div>
</div>
<?php endif; ?>

<?php if (!$is_admin_user): ?>
<div class="reception-refund-tools">
    <div>
        <strong>Receptionist refund assistance</strong>
        <span>You may view refund progress and submit a request for a guest. An administrator must review and process it.</span>
    </div>
    <button class="btn-process" type="button" data-action="open-reception-modal">Submit Guest Request</button>
</div>
<?php endif; ?>

<!-- Search & Date Filter Bar -->
<form method="GET" class="refund-filter-bar">
    <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="text" name="q" value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search REF-001, guest name, or email..." aria-label="Search booking reference or guest name">
    <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8'); ?>" aria-label="From date">
    <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8'); ?>" aria-label="To date">
    <button type="submit" class="btn-process">Filter</button>
    <?php if ($search_query !== '' || $date_from !== '' || $date_to !== ''): ?>
        <a href="?status=<?php echo urlencode($filter_status); ?>" class="btn-secondary-sm" style="text-decoration:none;display:inline-flex;align-items:center;">Clear</a>
    <?php endif; ?>
</form>

<!-- Status Tabs -->
<div class="filter-tabs">
    <?php foreach ($valid_statuses as $s):
        $label = $tab_labels[$s][0] ?? $s;
        $cnt   = $status_counts[$s] ?? 0;
        $tabHref = '?status=' . urlencode($s)
            . ($search_query !== '' ? '&q=' . urlencode($search_query) : '')
            . ($date_from !== '' ? '&date_from=' . urlencode($date_from) : '')
            . ($date_to !== '' ? '&date_to=' . urlencode($date_to) : '');
    ?>
        <a href="<?php echo htmlspecialchars($tabHref, ENT_QUOTES, 'UTF-8'); ?>"
           class="filter-tab <?php echo $filter_status === $s ? 'active' : ''; ?>">
            <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
            <?php if ($cnt > 0): ?>
                <span class="tab-badge"><?php echo (int)$cnt; ?></span>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<!-- Refund Cards -->
<?php if (empty($refunds)): ?>
    <div class="empty-refunds">
        <h3>No Refund Requests</h3>
        <p>There are no refund requests matching status: <strong><?php echo htmlspecialchars($tab_labels[$filter_status][0] ?? $filter_status, ENT_QUOTES, 'UTF-8'); ?></strong></p>
    </div>
<?php else: ?>
    <?php foreach ($refunds as $refund): ?>
        <?php
        $refundId = (int)$refund['id'];
        $guestNameEsc = htmlspecialchars((string)$refund['guest_name'], ENT_QUOTES, 'UTF-8');
        $guestEmailEsc = htmlspecialchars((string)($refund['guest_email'] ?? ''), ENT_QUOTES, 'UTF-8');
        $netRefundFormatted = number_format((float)$refund['net_refund'], 2);
        $items = is_array($refund['items'] ?? null) ? $refund['items'] : [];
        $cancelledAtDisplay = !empty($refund['cancelled_at']) ? date('M j, Y g:i A', strtotime((string)$refund['cancelled_at'])) : 'Not yet cancelled';
        $policyDisplay = (string)($refund['policy_name'] ?? 'Standard cancellation policy');
        ?>
        <div class="refund-card">
            <div class="refund-header">
                <div>
                    <div class="refund-ref">
                        REF-<?php echo str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT); ?>
                        <span class="status-badge-large status-<?php echo htmlspecialchars((string)$refund['status'], ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars(str_replace('_', ' ', (string)$refund['status']), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <?php if (!empty($refund['reconciliation_required'])): ?>
                            <span class="status-badge-large status-failed">Reconciliation Required</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size: 13px; color: var(--text-muted); margin-top: 3px;">
                        <?php echo $guestNameEsc; ?>
                        &nbsp;·&nbsp;
                        <a href="mailto:<?php echo $guestEmailEsc; ?>"
                           style="color: var(--primary); text-decoration: none; font-size: 12px;">
                            <?php echo $guestEmailEsc; ?>
                        </a>
                        <?php if (!empty($refund['guest_phone'])): ?>
                            &nbsp;·&nbsp; <?php echo htmlspecialchars((string)$refund['guest_phone'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="text-align: right;">
                    <div class="amount-highlight">₱ <?php echo $netRefundFormatted; ?></div>
                    <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">
                        Paid: ₱<?php echo number_format((float)$refund['display_total_paid'], 2); ?>
                        &middot; Refunded: ₱<?php echo number_format((float)$refund['display_refunded'], 2); ?>
                        &middot; Remaining: ₱<?php echo number_format((float)$refund['display_outstanding'], 2); ?>
                    </div>
                    <?php if ((float)$refund['refund_fee'] > 0): ?>
                        <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">
                            Cancellation fee: ₱ <?php echo number_format((float)$refund['refund_fee'], 2); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Details Grid -->
            <div class="refund-info">
                <div class="info-item">
                    <span class="info-label">Accommodation</span>
                    <span class="info-value"><?php echo htmlspecialchars((string)$refund['accommodation_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Stay Dates</span>
                    <span class="info-value"><?php echo htmlspecialchars(date('M j', strtotime((string)$refund['check_in'])) . ' – ' . date('M j, Y', strtotime((string)$refund['check_out'])), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Cancellation Date</span>
                    <span class="info-value"><?php echo htmlspecialchars($cancelledAtDisplay, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Applicable Policy</span>
                    <span class="info-value"><?php echo htmlspecialchars($policyDisplay, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Requested On</span>
                    <span class="info-value"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime((string)$refund['requested_at'])), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">Refund Method</span>
                    <span class="info-value">
                        <?php
                        echo ($refund['approved_refund_method'] ?? '') === 'manual_gcash'
                            ? 'Manual GCash'
                            : (($refund['preferred_refund_method'] ?? 'original_source') === 'manual_gcash' ? 'Guest Prefers GCash' : 'Original Source (' . htmlspecialchars((string)($refund['payment_method'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') . ')');
                        ?>
                    </span>
                </div>
                <?php if (!empty($refund['paymongo_refund_id'])): ?>
                    <div class="info-item">
                        <span class="info-label">Provider Ref</span>
                        <span class="info-value"><code><?php echo htmlspecialchars((string)$refund['paymongo_refund_id'], ENT_QUOTES, 'UTF-8'); ?></code></span>
                    </div>
                <?php elseif (!empty($refund['transfer_reference'])): ?>
                    <div class="info-item">
                        <span class="info-label">GCash Transfer Ref</span>
                        <span class="info-value"><code><?php echo htmlspecialchars((string)$refund['transfer_reference'], ENT_QUOTES, 'UTF-8'); ?></code></span>
                    </div>
                <?php endif; ?>
                <?php if (($refund['approved_refund_method'] ?? '') === 'manual_gcash' && $refund['status'] === 'completed'): ?>
                    <div class="info-item">
                        <span class="info-label">Guest Confirmation</span>
                        <span class="info-value" style="color:<?php echo $refund['guest_confirmed_at'] ? '#047857' : '#92400e'; ?>;font-weight:700"><?php echo $refund['guest_confirmed_at'] ? 'Confirmed received' : 'Awaiting confirmation'; ?></span>
                    </div>
                <?php endif; ?>
                <?php if (($refund['approved_refund_method'] ?? '') === 'manual_gcash' && $refund['status'] === 'awaiting_guest_details'): ?>
                    <div class="info-item">
                        <span class="info-label">Email Verification</span>
                        <span class="info-value" style="font-weight:700"><?php echo $refund['email_verified_at'] ? 'Email verified' : ($refund['verification_locked_at'] ? 'Locked' : ($refund['verification_last_sent_at'] ? 'OTP sent' : 'Not started')); ?></span>
                    </div>
                <?php endif; ?>
                <?php if (!empty($refund['approved_by'])): ?>
                    <div class="info-item">
                        <span class="info-label">Reviewed By</span>
                        <span class="info-value"><?php echo htmlspecialchars((string)$refund['approved_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Multi-Payment Refund Items Breakdown -->
            <?php if (!empty($items)): ?>
            <div class="refund-items-box">
                <div class="refund-reason-label" style="margin-bottom:6px;">Payment Breakdown (<?php echo count($items); ?> payment<?php echo count($items) > 1 ? 's' : ''; ?>)</div>
                <?php foreach ($items as $it):
                    $itId = (int)$it['id'];
                    $itStatus = (string)($it['status'] ?? 'pending');
                    $itIsPayMongo = stripos((string)($it['payment_method'] ?? ''), 'PayMongo') !== false;
                ?>
                    <div class="refund-item-row">
                        <div>
                            <strong>Payment #<?php echo (int)$it['payment_id']; ?></strong>
                            <span>(<?php echo htmlspecialchars((string)($it['payment_method'] ?? 'Payment'), ENT_QUOTES, 'UTF-8'); ?>)</span>
                            &mdash; Refund: <strong>₱<?php echo number_format((float)$it['refund_amount'], 2); ?></strong>
                            <span class="status-badge-large status-<?php echo htmlspecialchars($itStatus, ENT_QUOTES, 'UTF-8'); ?>" style="margin-left:6px;"><?php echo htmlspecialchars($itStatus, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php if (!empty($it['provider_refund_id'])): ?>
                                <code style="margin-left:6px;font-size:11px;"><?php echo htmlspecialchars((string)$it['provider_refund_id'], ENT_QUOTES, 'UTF-8'); ?></code>
                            <?php endif; ?>
                            <?php if (!empty($it['failure_reason'])): ?>
                                <div style="font-size:11.5px;color:#991b1b;margin-top:3px;"><?php echo htmlspecialchars((string)$it['failure_reason'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if ($is_admin_user && $itIsPayMongo && $refund_methods['paymongo'] && in_array($refund['status'], ['approved', 'processing', 'partially_refunded', 'failed'], true)): ?>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <?php if ($itStatus === 'pending' && empty($it['reconciliation_required'])): ?>
                                    <button type="button" class="btn-process" style="padding:5px 10px;font-size:12px;" data-action="process-paymongo" data-id="<?php echo $refundId; ?>" data-item-id="<?php echo $itId; ?>">Record PayMongo Refund</button>
                                <?php elseif ($itStatus === 'processing' || !empty($it['reconciliation_required'])): ?>
                                    <button type="button" class="btn-process" style="padding:5px 10px;font-size:12px;" data-action="sync-paymongo" data-id="<?php echo $refundId; ?>" data-item-id="<?php echo $itId; ?>">Verify PayMongo Status</button>
                                <?php elseif ($itStatus === 'failed'): ?>
                                    <button type="button" class="btn-approve" style="padding:5px 10px;font-size:12px;" data-action="retry-paymongo" data-id="<?php echo $refundId; ?>" data-item-id="<?php echo $itId; ?>">Verify &amp; Unlock Retry</button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Reason -->
            <div class="refund-reason">
                <div class="refund-reason-label">Guest Reason</div>
                <div class="refund-reason-text"><?php echo htmlspecialchars((string)($refund['reason'] ?? 'No reason provided'), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>

            <?php if ($refund['status'] === 'rejected' && !empty($refund['rejection_reason'])): ?>
                <div class="rejection-note" style="margin-bottom: 14px;">
                    <strong>Rejection Reason:</strong> <?php echo htmlspecialchars((string)$refund['rejection_reason'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <?php if (in_array($refund['status'], ['failed', 'partially_refunded'], true) && !empty($refund['failure_reason'])): ?>
                <div class="rejection-note" style="margin-bottom: 14px;">
                    <strong>Provider Failure / Reconciliation Note:</strong> <?php echo htmlspecialchars((string)$refund['failure_reason'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- Actions -->
            <div class="refund-actions">
                <?php if ($is_admin_user && $filter_status === 'requested'): ?>
                    <?php if ((float)$refund['net_refund'] > 0): ?>
                        <button type="button" class="btn-approve" data-action="approve-refund" data-id="<?php echo $refundId; ?>" data-guest="<?php echo $guestNameEsc; ?>" data-amount="<?php echo $netRefundFormatted; ?>">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                            Approve Request
                        </button>
                    <?php else: ?>
                        <span style="font-size:12px;color:#991b1b;font-weight:700;">Not refundable — approval disabled</span>
                    <?php endif; ?>
                    <button type="button" class="btn-reject" data-action="open-reject-modal" data-id="<?php echo $refundId; ?>" data-guest="<?php echo $guestNameEsc; ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        Reject
                    </button>
                <?php elseif ($is_admin_user && in_array($filter_status, ['approved', 'partially_refunded', 'failed'], true)): ?>
                    <?php if ((float)$refund['net_refund'] > 0): ?>
                        <?php
                        $approvedIsPayMongo = !empty($refund['has_paymongo_payment']);
                        $approvedManualAllowed = !empty($refund['manual_gcash_allowed']);
                        $hasAvailableApprovedRoute = false;
                        if ($approvedIsPayMongo && $refund_methods['paymongo']):
                            $hasAvailableApprovedRoute = true;
                        ?>
                            <button class="btn-approve" type="button" data-action="open-refund-link-modal" data-id="<?php echo $refundId; ?>" data-guest="<?php echo $guestNameEsc; ?>" data-email="<?php echo $guestEmailEsc; ?>">
                                Email Refund Link
                            </button>
                            <?php if (empty($items)): ?>
                            <button class="btn-process" type="button" data-action="process-paymongo" data-id="<?php echo $refundId; ?>">
                                Record PayMongo Refund
                            </button>
                            <?php endif; ?>
                            <a class="btn-process" href="https://dashboard.paymongo.com/login" target="_blank" rel="noopener noreferrer" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 3h7v7"/><path d="M10 14 21 3"/><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/></svg>
                                Open PayMongo Dashboard
                            </a>
                        <?php endif; ?>
                        <?php if ($approvedIsPayMongo && $approvedManualAllowed && $manual_refund_ready && $refund_methods['manual_gcash']):
                            $hasAvailableApprovedRoute = true;
                        ?>
                            <button class="btn-approve" type="button" data-action="send-manual-link" data-id="<?php echo $refundId; ?>" data-fallback="1">
                                Manual GCash Fallback
                            </button>
                        <?php endif; ?>
                        <?php if (!$approvedIsPayMongo && $manual_refund_ready && $refund_methods['manual_gcash']):
                            $hasAvailableApprovedRoute = true;
                        ?>
                            <button class="btn-approve" type="button" data-action="send-manual-link" data-id="<?php echo $refundId; ?>" data-fallback="0">
                                Email GCash Details Link
                            </button>
                        <?php endif; ?>
                        <?php if (!$hasAvailableApprovedRoute): ?>
                            <span style="font-size:12px;color:#92400e;font-weight:700">The applicable refund method is currently disabled.</span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="font-size:12px;color:#991b1b;font-weight:700;">₱0.00 refund — PayMongo actions disabled</span>
                    <?php endif; ?>
                    <?php if ($filter_status === 'approved'): ?>
                        <button class="btn-reject" type="button" data-action="cancel-approval" data-id="<?php echo $refundId; ?>">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                            Cancel Refund Approval
                        </button>
                    <?php endif; ?>
                <?php elseif ($is_admin_user && $filter_status === 'processing' && (float)$refund['net_refund'] > 0): ?>
                    <?php if ($refund_methods['paymongo']): ?>
                        <button class="btn-approve" type="button" data-action="open-refund-link-modal" data-id="<?php echo $refundId; ?>" data-guest="<?php echo $guestNameEsc; ?>" data-email="<?php echo $guestEmailEsc; ?>">
                            Email Refund Link
                        </button>
                        <?php if (empty($items)): ?>
                        <button class="btn-process" type="button" data-action="sync-paymongo" data-id="<?php echo $refundId; ?>">
                            Verify PayMongo Status
                        </button>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="font-size:12px;color:#92400e;font-weight:700">PayMongo refunds are disabled.</span>
                    <?php endif; ?>
                <?php elseif ($is_admin_user && $filter_status === 'awaiting_guest_details'): ?>
                    <?php if ($refund_methods['manual_gcash']): ?>
                        <button class="btn-approve" type="button" data-action="send-manual-link" data-id="<?php echo $refundId; ?>" data-fallback="0">Resend New Secure Link</button>
                    <?php else: ?>
                        <span style="font-size:12px;color:#92400e;font-weight:700">Manual GCash refunds are disabled.</span>
                    <?php endif; ?>
                    <?php if (!empty($refund['verification_locked_at'])): ?>
                        <button class="btn-secondary-sm" type="button" data-action="reset-verification" data-id="<?php echo $refundId; ?>">Reset Verification Lock</button>
                    <?php endif; ?>
                <?php elseif ($is_admin_user && $filter_status === 'details_submitted'): ?>
                    <?php if ($refund_methods['manual_gcash']): ?>
                        <button class="btn-process" type="button" data-action="open-manual-modal" data-id="<?php echo $refundId; ?>" data-account-name="<?php echo htmlspecialchars((string)($refund['gcash_account_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-mobile="<?php echo htmlspecialchars((string)($refund['gcash_mobile'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">Record GCash Transfer</button>
                    <?php else: ?>
                        <span style="font-size:12px;color:#92400e;font-weight:700">Manual GCash refunds are disabled.</span>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="button" class="btn-secondary-sm" data-action="view-details" data-id="<?php echo $refundId; ?>">
                    View Details
                </button>
                <span style="font-size: 12px; color: var(--text-muted); margin-left: auto;">
                    Total paid: ₱<?php echo number_format((float)$refund['display_total_paid'], 2); ?>
                </span>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
