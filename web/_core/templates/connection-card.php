<?php
// Path: _core/templates/connection-card.php
/**
 * -----------------------------------------------------------------------------
 * One connection's card 🔌 (D-291)
 * -----------------------------------------------------------------------------
 * The ONE way a connection to an outside service is drawn: its name, its state in
 * words, a few labelled facts, an optional note, and any buttons. The UK
 * government services page uses it now; a later list of other services reuses it,
 * so every connection page looks and behaves alike. It decides nothing: whether a
 * button is offered is the caller's judgement (`ConnectionSwitch` and the page's
 * own gates), and every button is a plain form post carrying the form token.
 *
 * Set `$card` before requiring this file:
 *   id        short unique word (becomes the card's anchor)
 *   name      the service's name
 *   badge     a Bootstrap colour word (success, secondary, warning, danger)
 *   state     the state in words ("Off", "On", ...)
 *   facts     list of [label, text] pairs, printed as plain text
 *   note      optional extra sentence
 *   forms     list of ['action' => address, 'fields' => [name => value], 'label' => text,
 *                      'class' => button class, 'help' => optional small text]
 * and `$csrf` (already escaped) for the form token.
 *
 * Everything is escaped here. No `<table>`, no script.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$ccEsc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<div class="card mb-3" id="svc-<?php echo $ccEsc((string) $card['id']); ?>" data-connection="<?php echo $ccEsc((string) $card['id']); ?>">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong><?php echo $ccEsc((string) $card['name']); ?></strong>
        <span class="badge bg-<?php echo $ccEsc((string) $card['badge']); ?>" data-connection-state="<?php echo $ccEsc((string) $card['id']); ?>"><?php echo $ccEsc((string) $card['state']); ?></span>
    </div>
    <div class="card-body">
        <div class="portal-data-list mb-2">
            <?php foreach ($card['facts'] as $ccFact): ?>
                <div class="portal-data-row">
                    <div class="col-md-3 fw-semibold"><?php echo $ccEsc((string) $ccFact[0]); ?></div>
                    <div class="col-md-9"><?php echo $ccEsc((string) $ccFact[1]); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if (($card['note'] ?? '') !== ''): ?>
            <p class="small text-secondary mb-2"><?php echo $ccEsc((string) $card['note']); ?></p>
        <?php endif; ?>
        <?php foreach (($card['forms'] ?? []) as $ccForm): ?>
            <form method="post" action="<?php echo $ccEsc((string) $ccForm['action']); ?>" class="d-inline-block me-2 mb-2">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <?php foreach ($ccForm['fields'] as $ccName => $ccValue): ?>
                    <input type="hidden" name="<?php echo $ccEsc((string) $ccName); ?>" value="<?php echo $ccEsc((string) $ccValue); ?>">
                <?php endforeach; ?>
                <button class="btn btn-sm <?php echo $ccEsc((string) ($ccForm['class'] ?? 'btn-outline-primary')); ?>" type="submit"><?php echo $ccEsc((string) $ccForm['label']); ?></button>
                <?php if (($ccForm['help'] ?? '') !== ''): ?>
                    <div class="form-text"><?php echo $ccEsc((string) $ccForm['help']); ?></div>
                <?php endif; ?>
            </form>
        <?php endforeach; ?>
    </div>
</div>
