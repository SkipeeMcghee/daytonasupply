<?php
$emailEvents = [
    'order_submitted' => 'Order Submitted',
    'order_approved' => 'Order Approved',
    'order_rejected' => 'Order Rejected',
    'account_verification' => 'Account Verification',
    'account_verified' => 'Account Verified',
    'account_unverified' => 'Account Unverified',
    'verification_resent' => 'Verification Resent',
    'password_reset' => 'Password Reset',
    'contact_form' => 'Contact Form',
    'general' => 'General',
];
$emailStatuses = [
    'sent' => 'Sent',
    'dev_file' => 'Dev File',
    'failed' => 'Failed',
];
$emailQueryParams = array_filter([
    'email_q' => $emailFilters['q'],
    'email_event' => $emailFilters['event_type'],
    'email_status' => $emailFilters['status'],
], function ($value) { return $value !== ''; });
?>
<section id="emails-section">
    <h3>Email History</h3>
    <p class="email-history-info">
        This history includes automated emails recorded from the email-log update forward. It does not reconstruct earlier production messages.
    </p>
    <?php if ($emailRetryNotice): ?>
        <div class="email-history-notice<?= !empty($emailRetryNotice['success']) ? '' : ' is-error' ?>" role="status">
            <?= htmlspecialchars((string)($emailRetryNotice['message'] ?? '')) ?>
        </div>
    <?php endif; ?>

    <form class="email-history-filters" method="get" action="managerportal.php">
        <input type="hidden" name="section" value="emails">
        <label>
            <span>Recipient or subject</span>
            <input type="search" name="email_q" value="<?= htmlspecialchars($emailFilters['q']) ?>" placeholder="Search recipient or subject">
        </label>
        <label>
            <span>Event</span>
            <select name="email_event">
                <option value="">All events</option>
                <?php foreach ($emailEvents as $value => $label): ?>
                    <option value="<?= htmlspecialchars($value) ?>"<?= $emailFilters['event_type'] === $value ? ' selected' : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>
            <span>Status</span>
            <select name="email_status">
                <option value="">All statuses</option>
                <?php foreach ($emailStatuses as $value => $label): ?>
                    <option value="<?= htmlspecialchars($value) ?>"<?= $emailFilters['status'] === $value ? ' selected' : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="action-btn small email-filter-submit">Filter</button>
        <a class="action-btn small email-filter-clear" href="<?= htmlspecialchars(managerPortalUrl('emails')) ?>">Clear Filters</a>
    </form>

    <div class="email-history-summary">
        <?= number_format((int)$emailResult['total']) ?> email<?= (int)$emailResult['total'] === 1 ? '' : 's' ?>
    </div>
    <div class="email-history-table-wrap">
        <table class="admin-table email-history-table">
            <thead>
                <tr>
                    <th>Date / Time</th>
                    <th>Recipient</th>
                    <th>Subject</th>
                    <th>Event</th>
                    <th>Status</th>
                    <th>Transport</th>
                    <th>Context</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($emailResult['rows'] as $email): ?>
                <?php
                    $eventLabel = $emailEvents[(string)$email['event_type']] ?? (string)$email['event_type'];
                    $statusLabel = $emailStatuses[(string)$email['status']] ?? (string)$email['status'];
                    $createdAt = strtotime((string)$email['created_at']);
                ?>
                <tr>
                    <td><?= htmlspecialchars($createdAt !== false ? date('n/j/Y g:i:s A', $createdAt) : (string)$email['created_at']) ?></td>
                    <td><?= htmlspecialchars((string)$email['to_email']) ?></td>
                    <td title="<?= htmlspecialchars((string)($email['body_preview'] ?? '')) ?>">
                        <?= htmlspecialchars((string)$email['subject']) ?>
                    </td>
                    <td><span class="email-event-badge"><?= htmlspecialchars($eventLabel) ?></span></td>
                    <td><span class="email-status-badge status-<?= htmlspecialchars((string)$email['status']) ?>"><?= htmlspecialchars($statusLabel) ?></span></td>
                    <td><?= htmlspecialchars((string)$email['transport']) ?></td>
                    <td class="email-history-context">
                        <?php if (!empty($email['order_id'])): ?>
                            <a href="<?= htmlspecialchars(managerPortalUrl('orders', [], 'order-' . (int)$email['order_id'])) ?>">Order #<?= (int)$email['order_id'] ?></a>
                        <?php endif; ?>
                        <?php if (!empty($email['customer_id'])): ?>
                            <a href="<?= htmlspecialchars(managerPortalUrl('customers')) ?>">Customer #<?= (int)$email['customer_id'] ?></a>
                        <?php endif; ?>
                        <?php if (empty($email['order_id']) && empty($email['customer_id'])): ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <button type="button" class="action-btn small email-view-button" data-email-id="<?= (int)$email['id'] ?>">View</button>
                        <?php if ((string)$email['status'] === 'failed'): ?>
                            <button type="button" class="action-btn small action-reject email-retry-button" data-email-id="<?= (int)$email['id'] ?>">Retry</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($emailResult['rows'])): ?>
                <tr><td colspan="8">No automated emails match these filters.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ((int)$emailResult['total_pages'] > 1): ?>
        <nav class="email-history-pagination" aria-label="Email history pages">
            <?php $previousPage = max(1, (int)$emailResult['page'] - 1); ?>
            <?php $nextPage = min((int)$emailResult['total_pages'], (int)$emailResult['page'] + 1); ?>
            <?php if ((int)$emailResult['page'] > 1): ?>
                <a class="action-btn small" href="<?= htmlspecialchars(managerPortalUrl('emails', $emailQueryParams + ['email_page' => $previousPage])) ?>">Prev</a>
            <?php endif; ?>
            <span>Page <?= (int)$emailResult['page'] ?> of <?= (int)$emailResult['total_pages'] ?></span>
            <?php if ((int)$emailResult['page'] < (int)$emailResult['total_pages']): ?>
                <a class="action-btn small" href="<?= htmlspecialchars(managerPortalUrl('emails', $emailQueryParams + ['email_page' => $nextPage])) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>

    <dialog class="email-detail-dialog" id="emailDetailDialog" aria-labelledby="emailDetailTitle">
        <div class="email-detail-head">
            <div>
                <h4 id="emailDetailTitle">Email Details</h4>
                <p id="emailDetailEvent"></p>
            </div>
            <button type="button" class="email-detail-close" aria-label="Close email details">&times;</button>
        </div>
        <dl class="email-detail-meta">
            <div><dt>Date</dt><dd id="emailDetailDate"></dd></div>
            <div><dt>Recipient</dt><dd id="emailDetailRecipient"></dd></div>
            <div><dt>Subject</dt><dd id="emailDetailSubject"></dd></div>
            <div><dt>From</dt><dd id="emailDetailFrom"></dd></div>
            <div><dt>Reply-To</dt><dd id="emailDetailReplyTo"></dd></div>
            <div><dt>Transport</dt><dd id="emailDetailTransport"></dd></div>
            <div><dt>Status</dt><dd id="emailDetailStatus"></dd></div>
        </dl>
        <div class="email-detail-error" id="emailDetailError" hidden></div>
        <div class="email-detail-body-head">
            <strong>Plain-text body</strong>
            <button type="button" class="action-btn small" id="emailCopyBody">Copy Body</button>
        </div>
        <pre class="email-detail-body" id="emailDetailBody"></pre>
        <div class="email-detail-loading" id="emailDetailLoading" role="status">Loading email…</div>
    </dialog>

    <dialog class="email-retry-dialog" id="emailRetryDialog" aria-labelledby="emailRetryTitle">
        <form id="emailRetryForm" method="post" action="managerportal.php">
            <input type="hidden" name="section" value="emails">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['manager_csrf']) ?>">
            <input type="hidden" name="retry_email_log" id="emailRetryId">
            <input type="hidden" name="email_q" value="<?= htmlspecialchars($emailFilters['q']) ?>">
            <input type="hidden" name="email_event" value="<?= htmlspecialchars($emailFilters['event_type']) ?>">
            <input type="hidden" name="email_status" value="<?= htmlspecialchars($emailFilters['status']) ?>">
            <input type="hidden" name="email_page" value="<?= (int)$emailResult['page'] ?>">
            <h4 id="emailRetryTitle">Retry failed email?</h4>
            <p>Only the selected failed message will be retried. A new history row will record the attempt.</p>
            <div class="email-retry-feedback" id="emailRetryFeedback" role="status" hidden></div>
            <div class="email-retry-actions">
                <button type="button" class="action-btn small email-retry-cancel">Cancel</button>
                <button type="submit" class="action-btn small action-reject" id="emailRetrySubmit">Retry Email</button>
            </div>
        </form>
    </dialog>
</section>
