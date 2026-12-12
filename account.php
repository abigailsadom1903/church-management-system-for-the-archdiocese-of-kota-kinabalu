<?php
session_start();
require __DIR__ . '/config/db.php';

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Church Admins and the Super Admin manage their own account here (public users use profile.php).
$role = $_SESSION['role'] ?? '';
if (empty($_SESSION['user_id']) || !in_array($role, ['church_admin', 'super_admin'], true)) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$isSuper = $role === 'super_admin';
$dashboard = $isSuper ? 'superadmin/dashboard.php' : 'churchadmin/dashboard.php';
$adminId = (int)$_SESSION['user_id'];

$stmt = $pdo->prepare('SELECT * FROM admin WHERE admin_id = ?');
$stmt->execute([$adminId]);
$me = $stmt->fetch();
if (!$me) {   // the account was removed while the session was still alive
    session_destroy();
    header('Location: login.php');
    exit;
}

$church = null;
if ($me['church_id']) {
    $stmt = $pdo->prepare('SELECT church_name, church_location FROM church_info WHERE church_info_id = ?');
    $stmt->execute([(int)$me['church_id']]);
    $church = $stmt->fetch();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$errors = [];
$pwErrors = [];
$old = [
    'name'    => $me['admin_name'],
    'email'   => $me['admin_email'],
    'contact' => (string)$me['admin_contact'],
    'address' => (string)$me['admin_address'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'remove_photo') {
        if ($me['admin_photo'] && preg_match('/^[\w.-]+$/', $me['admin_photo'])) @unlink(__DIR__ . '/uploads/admin_photos/' . $me['admin_photo']);
        $pdo->prepare('UPDATE admin SET admin_photo = NULL WHERE admin_id = ?')->execute([$adminId]);
        $_SESSION['flash'] = 'Your photo was removed. ' . ($isSuper ? 'The Catholic Archdiocesan Centre photo is shown instead.' : 'Your church\'s photo is shown instead.');
        header('Location: account.php');
        exit;
    } elseif (($_POST['action'] ?? '') === 'photo') {
        // New profile photo: JPG, PNG or WebP up to 3 MB, checked by its content (same rules as parishioners' photos).
        $up = $_FILES['photo'] ?? null;
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $info = $up && $up['error'] === UPLOAD_ERR_OK ? @getimagesize($up['tmp_name']) : false;
        if (!$up || $up['error'] === UPLOAD_ERR_NO_FILE) $errors['photo'] = 'Please choose a photo.';
        elseif ($up['error'] !== UPLOAD_ERR_OK) $errors['photo'] = 'The photo could not be uploaded. Please try again.';
        elseif ($up['size'] > 3 * 1024 * 1024) $errors['photo'] = 'The photo must be 3 MB or smaller.';
        elseif (!$info || !isset($types[$info[2]])) $errors['photo'] = 'Please choose a JPG, PNG or WebP image.';
        else {
            $dir = __DIR__ . '/uploads/admin_photos';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $file = 'admin-' . $adminId . '-' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
            if (!move_uploaded_file($up['tmp_name'], $dir . '/' . $file)) {
                $errors['photo'] = 'The photo could not be saved.';
            } else {
                $pdo->prepare('UPDATE admin SET admin_photo = ? WHERE admin_id = ?')->execute([$file, $adminId]);
                if ($me['admin_photo'] && preg_match('/^[\w.-]+$/', $me['admin_photo'])) @unlink($dir . '/' . $me['admin_photo']);   // the old one
                $_SESSION['flash'] = 'Your profile photo was updated.';
                header('Location: account.php');
                exit;
            }
        }
    } elseif (($_POST['action'] ?? '') === 'password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!password_verify($current, $me['admin_password'])) $pwErrors['current_password'] = 'That is not your current password.';
        if (mb_strlen($new) < 8) $pwErrors['new_password'] = 'Please choose a password of at least 8 characters.';
        if ($new !== $confirm) $pwErrors['confirm_password'] = 'The passwords do not match.';

        if (!$pwErrors) {
            $pdo->prepare('UPDATE admin SET admin_password = ? WHERE admin_id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $adminId]);
            $_SESSION['flash'] = 'Your password has been changed.';
            header('Location: account.php');
            exit;
        }
    } else {
        $old['name']    = trim($_POST['name'] ?? '');
        $old['email']   = trim($_POST['email'] ?? '');
        $old['contact'] = trim($_POST['contact'] ?? '');
        $old['address'] = trim(str_replace("\r\n", "\n", $_POST['address'] ?? ''));

        if ($old['name'] === '' || mb_strlen($old['name']) > 100) {
            $errors['name'] = 'Please enter your full name.';
        }
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 100) {
            $errors['email'] = 'Please enter a valid email address.';
        } else {
            $dup = $pdo->prepare('SELECT 1 FROM admin WHERE admin_email = ? AND admin_id <> ?');
            $dup->execute([$old['email'], $adminId]);
            if ($dup->fetch()) $errors['email'] = 'Another account already uses this email.';
        }
        if ($old['contact'] !== '' && (mb_strlen($old['contact']) > 50 || !preg_match('/^\+?[0-9][0-9\s\-()]{6,25}$/', $old['contact']))) {
            $errors['contact'] = 'Please enter a valid phone number.';
        }
        if (mb_strlen($old['address']) > 255) {
            $errors['address'] = 'Please keep your address under 255 characters.';
        }

        if (!$errors) {
            $pdo->prepare('UPDATE admin SET admin_name = ?, admin_email = ?, admin_contact = ?, admin_address = ? WHERE admin_id = ?')
                ->execute([$old['name'], $old['email'], $old['contact'] ?: null, $old['address'] ?: null, $adminId]);
            $_SESSION['user_name'] = $old['name'];
            $_SESSION['flash'] = 'Profile updated.';
            header('Location: account.php');
            exit;
        }
    }
}

$name = $old['name'] ?: $me['admin_name'];
$parts = preg_split('/\s+/', trim($name)) ?: [];
$initials = strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));

$pageTitle = 'Profile Information';
$activeNav = '';
include __DIR__ . '/includes/header.php';

function acc_class(array $errors, string $key): string { return isset($errors[$key]) ? 'pfield has-error' : 'pfield'; }
/** Small line icons for this page. */
function acc_icon(string $n, int $s = 16): string
{
    $p = [
        'user'   => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'lock'   => '<rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'mail'   => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
        'phone'  => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2Z"/>',
        'church' => '<path d="m18 7 4 2v11a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9l4-2"/><path d="M14 22v-4a2 2 0 0 0-4 0v4"/><path d="M18 22V5l-6-3-6 3v17"/><path d="M12 7v5"/><path d="M10 9h4"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
        'eye'    => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        'check'  => '<path d="M20 6 9 17l-5-5"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>',
        'cal'    => '<rect width="18" height="18" x="3" y="4" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/>',
    ];
    return '<svg width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$n] ?? '') . '</svg>';
}
$ownPhoto = admin_own_photo($me['admin_photo'] ?? null);
?>
<main class="profile-page acx">
    <?php back_button($dashboard, 'Back to dashboard'); ?>
    <header class="acx-heading">
        <span class="acx-eyebrow">Account</span>
        <h1>My Profile</h1>
        <p><?= $isSuper ? 'Your Super Admin account details and password.' : 'Your account details and password for ' . e($church['church_name'] ?? 'your parish') . '.' ?></p>
    </header>

    <?php if ($flash): ?><div class="alert success profile-alert" role="status"><?= e($flash) ?></div><?php endif; ?>
    <?php if (isset($errors['form'])): ?><div class="alert profile-alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>
    <?php if ($errors && !isset($errors['form']) && !isset($errors['photo'])): ?><div class="alert profile-alert" role="alert">Your changes were not saved. Please check the highlighted fields.</div><?php endif; ?>

    <div class="acx-layout">
        <!-- Who you are -->
        <aside class="acx-id" aria-label="Your account">
            <div class="acx-banner" aria-hidden="true"></div>
            <div class="acx-avatar">
                <?php if ($shownPhoto = admin_profile_photo()): ?>
                    <div class="avatar-lg" data-photo-view><img src="<?= e($shownPhoto) ?>" alt="Your profile photo" id="avatar-img"></div>
                <?php else: ?>
                    <div class="avatar-lg is-initials" data-photo-view><span><?= e($initials) ?></span><img src="" alt="Your profile photo" id="avatar-img" hidden></div>
                <?php endif; ?>
                <label class="acx-cam" title="Upload a new photo">
                    <?= acc_icon('upload', 15) ?><span class="sr-only">Upload a new photo</span>
                    <input type="file" name="photo" id="photo-input" form="photo-form" accept="image/jpeg,image/png,image/webp" data-adjust="1:1" data-adjust-shape="round" hidden>
                </label>
            </div>
            <h2 class="acx-name"><?= e($me['admin_name']) ?></h2>
            <span class="acc-role-badge"><?= acc_icon('shield', 12) ?> <?= $isSuper ? 'Super Admin' : 'Church Admin' ?></span>

            <ul class="acx-facts">
                <?php if (!$isSuper && $church): ?><li><?= acc_icon('church', 15) ?><span><b><?= e($church['church_name']) ?></b><small><?= e($church['church_location']) ?></small></span></li><?php endif; ?>
                <li><?= acc_icon('mail', 15) ?><span><?= e($me['admin_email']) ?></span></li>
                <li><?= acc_icon('phone', 15) ?><span><?= $me['admin_contact'] ? e($me['admin_contact']) : '<em>No contact number</em>' ?></span></li>
            </ul>

            <div class="acx-photo-actions">
                <label class="acx-btn-soft"><?= acc_icon('upload', 14) ?> Upload new photo
                    <input type="file" form="photo-form" accept="image/jpeg,image/png,image/webp" data-adjust="1:1" data-adjust-shape="round" data-photo-proxy hidden>
                </label>
                <?php if ($ownPhoto): ?>
                    <button type="submit" form="photo-form" name="action" value="remove_photo" class="remove-photo" formnovalidate data-confirm="Remove your profile photo? <?= $isSuper ? 'The Catholic Archdiocesan Centre photo' : 'Your church&rsquo;s photo' ?> will be shown instead.">Remove photo</button>
                <?php else: ?>
                    <small class="acc-photo-note"><?= $isSuper ? 'Showing the Catholic Archdiocesan Centre until you upload your own photo.' : 'Showing your church&rsquo;s photo until you upload your own.' ?></small>
                <?php endif; ?>
                <?php if (isset($errors['photo'])): ?><span class="row-error"><?= e($errors['photo']) ?></span><?php endif; ?>
            </div>

            <dl class="acx-meta">
                <?php if (!empty($me['created_at'])): ?><div><dt><?= acc_icon('cal', 13) ?> Member since</dt><dd><?= e(date('j M Y', strtotime($me['created_at']))) ?></dd></div><?php endif; ?>
                <?php if (!empty($me['updated_at'])): ?><div><dt><?= acc_icon('check', 13) ?> Last updated</dt><dd><?= e(date('j M Y', strtotime($me['updated_at']))) ?></dd></div><?php endif; ?>
            </dl>
        </aside>

        <div class="acx-main">
            <!-- Personal details -->
            <form method="post" action="account.php" class="acx-card" id="acx-details" novalidate>
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <header class="acx-card-head">
                    <span class="acx-card-ico"><?= acc_icon('user', 18) ?></span>
                    <div><h2>Personal details</h2><p>How the parish office<?= $isSuper ? '' : ' and the Super Admin' ?> can reach you.</p></div>
                </header>
                <div class="acx-grid">
                    <div class="<?= acc_class($errors, 'name') ?>">
                        <label for="name">Full name</label>
                        <input type="text" id="name" name="name" maxlength="100" autocomplete="name" value="<?= e($old['name']) ?>" required>
                        <?php if (isset($errors['name'])): ?><span class="row-error"><?= e($errors['name']) ?></span><?php endif; ?>
                    </div>
                    <div class="<?= acc_class($errors, 'email') ?>">
                        <label for="email">Email address</label>
                        <input type="email" id="email" name="email" maxlength="100" autocomplete="email" value="<?= e($old['email']) ?>" required>
                        <?php if (isset($errors['email'])): ?><span class="row-error"><?= e($errors['email']) ?></span><?php else: ?><small class="acx-help">Used to sign in and for system emails.</small><?php endif; ?>
                    </div>
                    <div class="<?= acc_class($errors, 'contact') ?>">
                        <label for="contact">Contact number</label>
                        <input type="tel" id="contact" name="contact" maxlength="50" autocomplete="tel" placeholder="+60" value="<?= e($old['contact']) ?>">
                        <?php if (isset($errors['contact'])): ?><span class="row-error"><?= e($errors['contact']) ?></span><?php endif; ?>
                    </div>
                    <?php if (!$isSuper): ?>
                        <div class="pfield">
                            <label>Assigned church</label>
                            <div class="acx-locked"><?= acc_icon('lock', 14) ?> <?= e($church['church_name'] ?? 'Not assigned') ?></div>
                            <small class="acx-help">Only the Super Admin can change this.</small>
                        </div>
                    <?php endif; ?>
                    <div class="<?= acc_class($errors, 'address') ?> is-wide">
                        <label for="address">Address</label>
                        <textarea id="address" name="address" rows="2" maxlength="255" autocomplete="street-address"><?= e($old['address']) ?></textarea>
                        <?php if (isset($errors['address'])): ?><span class="row-error"><?= e($errors['address']) ?></span><?php endif; ?>
                    </div>
                </div>
                <footer class="acx-foot">
                    <span class="acx-dirty" data-dirty hidden>Unsaved changes</span>
                    <a href="<?= e($dashboard) ?>" class="btn-cancel">Cancel</a>
                    <button type="submit" class="btn-save" data-save><?= acc_icon('check', 15) ?> Save changes</button>
                </footer>
            </form>

            <!-- Password -->
            <section class="acx-card" aria-label="Change password">
                <header class="acx-card-head">
                    <span class="acx-card-ico is-gold"><?= acc_icon('lock', 18) ?></span>
                    <div><h2>Password &amp; security</h2><p>Use at least 8 characters. A mix of letters, numbers and symbols is safest.</p></div>
                </header>
                <?php if ($pwErrors): ?><div class="alert profile-alert" role="alert">Your password was not changed. Please check the highlighted fields.</div><?php endif; ?>
                <form method="post" action="account.php" class="acc-pw-form" id="acx-pw" novalidate>
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="action" value="password">
                    <div class="acx-grid">
                        <div class="<?= acc_class($pwErrors, 'current_password') ?> is-wide acx-pw-half">
                            <label for="current_password">Current password</label>
                            <div class="acx-pw"><input type="password" id="current_password" name="current_password" autocomplete="current-password" required><button type="button" class="acx-eye" aria-label="Show password" data-eye><?= acc_icon('eye', 16) ?></button></div>
                            <?php if (isset($pwErrors['current_password'])): ?><span class="row-error"><?= e($pwErrors['current_password']) ?></span><?php endif; ?>
                        </div>
                        <div class="<?= acc_class($pwErrors, 'new_password') ?>">
                            <label for="new_password">New password</label>
                            <div class="acx-pw"><input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="8" required><button type="button" class="acx-eye" aria-label="Show password" data-eye><?= acc_icon('eye', 16) ?></button></div>
                            <div class="acx-meter" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
                            <small class="acx-strength" id="acx-strength" aria-live="polite"></small>
                            <?php if (isset($pwErrors['new_password'])): ?><span class="row-error"><?= e($pwErrors['new_password']) ?></span><?php endif; ?>
                        </div>
                        <div class="<?= acc_class($pwErrors, 'confirm_password') ?>">
                            <label for="confirm_password">Confirm new password</label>
                            <div class="acx-pw"><input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="8" required><button type="button" class="acx-eye" aria-label="Show password" data-eye><?= acc_icon('eye', 16) ?></button></div>
                            <?php if (isset($pwErrors['confirm_password'])): ?><span class="row-error"><?= e($pwErrors['confirm_password']) ?></span><?php endif; ?>
                        </div>
                    </div>
                    <ul class="acx-rules" id="acx-rules">
                        <li data-rule="len"><?= acc_icon('check', 13) ?> At least 8 characters</li>
                        <li data-rule="mix"><?= acc_icon('check', 13) ?> Letters and a number</li>
                        <li data-rule="match"><?= acc_icon('check', 13) ?> Both new passwords match</li>
                    </ul>
                    <footer class="acx-foot">
                        <button type="submit" class="btn-save"><?= acc_icon('lock', 15) ?> Change password</button>
                    </footer>
                </form>
            </section>
        </div>
    </div>
</main>
<form method="post" action="account.php" enctype="multipart/form-data" id="photo-form" hidden>
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="photo">
</form>
<script>
(function () {
    // Choosing a photo shows it straight away and saves it (nothing else on the page is submitted).
    // The "Upload new photo" button hands its file to the main photo input, so one upload path is used.
    var input = document.getElementById('photo-input'), img = document.getElementById('avatar-img');
    var proxy = document.querySelector('[data-photo-proxy]');
    function chosen(file) {
        if (!file) return;
        if (file.size > 3 * 1024 * 1024) { alert('The photo must be 3 MB or smaller.'); return false; }
        if (img) {
            img.src = URL.createObjectURL(file);
            img.hidden = false;
            var initials = img.parentNode.querySelector('span');
            if (initials) initials.remove();
            img.parentNode.classList.remove('is-initials');
        }
        document.getElementById('photo-form').submit();
    }
    if (input) input.addEventListener('change', function () { if (chosen(input.files[0]) === false) input.value = ''; });
    if (proxy && input) proxy.addEventListener('change', function () {
        if (!proxy.files[0]) return;
        try { var dt = new DataTransfer(); dt.items.add(proxy.files[0]); input.files = dt.files; } catch (e) {}
        if (chosen(proxy.files[0]) === false) proxy.value = '';
    });

    // Personal details: Save lights up only when something changed.
    var form = document.getElementById('acx-details'), save = form.querySelector('[data-save]'), dirty = form.querySelector('[data-dirty]');
    function snap() { return Array.prototype.map.call(form.elements, function (el) { return el.name + '=' + el.value; }).join('&'); }
    var start = snap(), hasErr = !!form.querySelector('.has-error');
    function check() { var ch = hasErr || snap() !== start; save.disabled = !ch; dirty.hidden = !ch || hasErr; }
    form.addEventListener('input', check); check();

    // Password: show/hide, strength meter and the live checklist.
    document.querySelectorAll('[data-eye]').forEach(function (b) {
        b.addEventListener('click', function () {
            var f = b.previousElementSibling, show = f.type === 'password';
            f.type = show ? 'text' : 'password';
            b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            b.classList.toggle('is-on', show);
        });
    });
    var np = document.getElementById('new_password'), cp = document.getElementById('confirm_password');
    var meter = document.querySelectorAll('.acx-meter i'), label = document.getElementById('acx-strength'), rules = document.getElementById('acx-rules');
    function pw() {
        var v = np.value, score = 0;
        if (v.length >= 8) score++;
        if (v.length >= 12) score++;
        if (/[a-z]/i.test(v) && /\d/.test(v)) score++;
        if (/[^a-z0-9]/i.test(v) || (/[a-z]/.test(v) && /[A-Z]/.test(v))) score++;
        if (v.length < 8) score = Math.min(score, 1);
        var names = ['', 'Weak', 'Fair', 'Good', 'Strong'], cls = ['', 'is-1', 'is-2', 'is-3', 'is-4'];
        meter.forEach(function (m, i) { m.className = v && i < score ? cls[score] : ''; });
        label.textContent = v ? names[score] || 'Weak' : '';
        label.className = 'acx-strength ' + (v ? cls[score || 1] : '');
        rules.querySelector('[data-rule=len]').classList.toggle('is-ok', v.length >= 8);
        rules.querySelector('[data-rule=mix]').classList.toggle('is-ok', /[a-z]/i.test(v) && /\d/.test(v));
        rules.querySelector('[data-rule=match]').classList.toggle('is-ok', v !== '' && v === cp.value);
    }
    np.addEventListener('input', pw); cp.addEventListener('input', pw);
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
