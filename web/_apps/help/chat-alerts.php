<?php
// Path: apps/help/chat-alerts.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre — Chat alerts 💬
 * -----------------------------------------------------------------------------
 * For an organisation's administrator: how to get the incoming-webhook address
 * from Microsoft Teams (Workflows), Slack or Google Chat, what the portal then
 * posts, what it never posts, and what to do when the test message does not
 * arrive. No address of any company is written here on purpose: the privacy
 * pages and check_outside_hosts_named.py own where the portal sends.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Chat alerts';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Chat alerts' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-comments me-2"></i>Chat alerts</h1>
        <p class="text-secondary mb-0">Post a short note in your organisation's Teams, Slack or Google Chat channel when something happens here.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<section class="mb-5">
    <h2 class="h4 mb-3">What it does</h2>
    <p>
        You paste one address that your chat service gave you for a channel. You tick what may post there. From then on the
        portal posts a short note in that channel when one of the ticked things happens:
    </p>
    <ul>
        <li><strong>New announcements</strong>: the title of the announcement and a link to it. Not its words.</li>
        <li><strong>Urgent alerts</strong>: an announcement marked urgent, and an emergency or critical-alert text sent from Admin, SMS. The
            note carries the words that were sent, so do not put a name or private detail in an urgent broadcast.</li>
        <li><strong>Rota changes</strong>: that a duty was added, moved or swapped. The role and the day, with a link. Never who is on it.</li>
    </ul>
    <p class="mb-0">
        <strong>It never posts</strong> prayer requests, thanks and praise, pastoral care, children's check-in, giving, visitors, the member
        directory or anything else about a person. That is built in, not a setting. Everyone in the channel can read what is posted, and
        the chat company keeps it, so it is kept to public words.
    </p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">Getting the address</h2>
    <h3 class="h6">Microsoft Teams</h3>
    <ol>
        <li>In Teams, open the channel, choose the three dots next to its name, then <em>Workflows</em>.</li>
        <li>Choose <em>Post to a channel when a webhook request is received</em> and follow the steps.</li>
        <li>Copy the web address it gives you at the end. It begins <code>https://</code> and is long.</li>
    </ol>
    <h3 class="h6">Slack</h3>
    <ol>
        <li>In Slack, create an app for your workspace (or use one you already have) and switch on <em>Incoming Webhooks</em>.</li>
        <li>Choose <em>Add New Webhook to Workspace</em> and pick the channel.</li>
        <li>Copy the <em>Webhook URL</em> it shows.</li>
    </ol>
    <h3 class="h6">Google Chat</h3>
    <ol>
        <li>In Google Chat, open the space, choose its name, then <em>Apps &amp; integrations</em>, then <em>Webhooks</em>.</li>
        <li>Add a webhook, give it a name and copy its URL.</li>
    </ol>
    <p class="mb-0">The portal accepts only addresses from those three services, and only ones that begin <code>https://</code>.</p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">Setting it up here</h2>
    <ol>
        <li>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/chat-alerts'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Chat alerts</a>.</li>
        <li>Paste the address and tick what may post, then press <strong>Save</strong>.</li>
        <li>Press <strong>Send a test message</strong>. A note headed "Test message" should appear in the channel within a few seconds.</li>
    </ol>
    <p class="mb-0">
        The address is a password: anyone holding it can post in your channel. The portal stores it encrypted, never writes it to a log, and
        never shows it again, not even part of it. To change it, paste a new one over it. To stop, press <strong>Remove the address</strong>.
        Each organisation has its own address, so one organisation can never post in another's channel.
    </p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">If the test message does not arrive</h2>
    <ul>
        <li><strong>"answered with an error"</strong>: the webhook was probably deleted or switched off in the chat service. Make a new one and paste it here.</li>
        <li><strong>"refused"</strong>: the address leads somewhere the portal is not allowed to send, or its name could not be found. Check you copied it whole.</li>
        <li><strong>"could not be reached" or "took too long"</strong>: the chat service did not answer. Try again in a minute.</li>
        <li><strong>"cannot be read"</strong> on the page: the portal's encryption key has changed since the address was saved. Paste the address again.</li>
    </ul>
    <p class="mb-0">
        A note that fails is tried again automatically, up to six times over about a day, when the portal's scheduled retry job is running
        (the same one that retries webhooks; Admin, Maintenance shows whether it is). The list at the bottom of the Chat alerts page shows
        what happened to the last ten notes.
    </p>
</section>

<section class="mb-5">
    <h2 class="h4 mb-3">Good to know</h2>
    <ul class="mb-0">
        <li>An announcement scheduled for later is not posted when its time comes; only one that is visible when you save it, or when it is approved, is.</li>
        <li>Quiet hours do not apply: a channel is not a person, so notes are not held for the Sabbath.</li>
        <li>This is separate from Webhooks, which send a signed, machine-readable message to another system.</li>
    </ul>
</section>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
