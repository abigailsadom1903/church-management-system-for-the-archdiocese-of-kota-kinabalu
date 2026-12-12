<?php
// Super Admin: edit the public "About Us" section (photo, heading, text, contact details, map)
// and, with the same contact details, the footer.
require __DIR__ . '/../includes/auth.php';
require_role('super_admin');
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/site_content.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

const ABOUT_PHOTO_MAX = 5 * 1024 * 1024;
$uploadDir = dirname(__DIR__) . '/uploads/site';

$saved = site_content();
$f = $saved;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['about_eyebrow', 'about_title', 'about_body', 'contact_address', 'contact_phone', 'contact_fax', 'contact_email', 'map_query'] as $k) {
        $f[$k] = trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? '')));
    }

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $errors['form'] = 'Your session expired. Please try again.';
    } else {
        if (mb_strlen($f['about_eyebrow']) > 60) $errors['about_eyebrow'] = 'Keep the small heading under 60 characters.';
        if ($f['about_title'] === '' || mb_strlen($f['about_title']) > 150) $errors['about_title'] = 'Enter a heading (up to 150 characters).';
        if ($f['about_body'] === '' || mb_strlen($f['about_body']) > 3000) $errors['about_body'] = 'Enter the text (up to 3,000 characters).';
        if ($f['contact_address'] === '' || mb_strlen($f['contact_address']) > 300) $errors['contact_address'] = 'Enter the address (up to 300 characters).';
        if (mb_strlen($f['contact_phone']) > 100) $errors['contact_phone'] = 'Keep the telephone numbers under 100 characters.';
        if (mb_strlen($f['contact_fax']) > 60) $errors['contact_fax'] = 'Keep the fax number under 60 characters.';
        if ($f['contact_email'] !== '' && (!filter_var($f['contact_email'], FILTER_VALIDATE_EMAIL) || mb_strlen($f['contact_email']) > 100)) $errors['contact_email'] = 'Enter a valid email address, or leave it empty.';
        if (mb_strlen($f['map_query']) > 300) $errors['map_query'] = 'Keep the map location under 300 characters.';

        // New photo (optional): JPG, PNG or WebP, checked by its content, not its name.
        $newPhoto = null;
        $up = $_FILES['photo'] ?? null;
        if (!$errors && $up && $up['error'] !== UPLOAD_ERR_NO_FILE) {
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            $info = $up['error'] === UPLOAD_ERR_OK ? @getimagesize($up['tmp_name']) : false;
            if ($up['error'] !== UPLOAD_ERR_OK) $errors['photo'] = 'The photo could not be uploaded. Please try again.';
            elseif ($up['size'] > ABOUT_PHOTO_MAX) $errors['photo'] = 'The photo must be 5 MB or smaller.';
            elseif (!$info || !isset($types[$info[2]])) $errors['photo'] = 'Please choose a JPG, PNG or WebP image.';
            else {
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $newPhoto = 'about-' . bin2hex(random_bytes(6)) . '.' . $types[$info[2]];
                if (!move_uploaded_file($up['tmp_name'], $uploadDir . '/' . $newPhoto)) {
                    $newPhoto = null;
                    $errors['photo'] = 'The photo could not be saved.';
                }
            }
        }

        if (!$errors) {
            $f['about_photo'] = $newPhoto ?? (!empty($_POST['reset_photo']) ? '' : $saved['about_photo']);
            $content = array_intersect_key($f, SITE_CONTENT_DEFAULTS);
            if (site_data_save(['content' => $content, 'content_changed' => ['at' => date('Y-m-d H:i:s'), 'by' => (string)($_SESSION['user_name'] ?? '')]])) {
                // The replaced upload is no longer used by anything.
                $old = $saved['about_photo'];
                if ($old !== '' && $old !== $f['about_photo'] && preg_match('/^[\w.-]+$/', $old)) @unlink($uploadDir . '/' . $old);
                header('Location: ../index.php?about_saved=1#about');
                exit;
            }
            $errors['form'] = 'The changes could not be saved (the uploads/site folder is not writable).';
        }
        if ($newPhoto) @unlink($uploadDir . '/' . $newPhoto);   // don't keep an upload from a failed save
    }
}

function fc(array $errors, string $key): string { return isset($errors[$key]) ? 'pfield has-error' : 'pfield'; }
function err(array $errors, string $key): void { if (isset($errors[$key])) echo '<span class="row-error">' . e($errors[$key]) . '</span>'; }

$pageTitle = 'Edit About Us';
$roleLabel = 'Super Admin';
include __DIR__ . '/../includes/dashboard_header.php';
$firstPara = trim(preg_split("/\n\s*\n/", str_replace("\r\n", "\n", (string)$f['about_body']))[0] ?? '');
?>
<div class="adx abx">
    <?php back_button('dashboard.php', 'Back to dashboard'); ?>
    <header class="rgx-head adx-head">
        <span class="srx-head-ico" aria-hidden="true"><?= dash_icon('church', 26) ?></span>
        <div class="rgx-title">
            <span class="rgx-kicker">Public site &middot; About Us</span>
            <h1>About Us &amp; contact details</h1>
            <p class="rgx-facts"><span>The About Us section of the public site. The telephone and email also appear in the footer of every page.</span></p>
        </div>
        <a class="ctx-btn" href="../index.php#about" target="_blank" rel="noopener"><?= dash_icon('globe', 15) ?> View on the site</a>
    </header>

    <?php if (isset($errors['form'])): ?><div class="alert" role="alert"><?= e($errors['form']) ?></div><?php endif; ?>
    <?php if ($errors && !isset($errors['form'])): ?><div class="alert" role="alert">Nothing was saved. Please check the highlighted fields.</div><?php endif; ?>

    <form method="post" action="about.php" enctype="multipart/form-data" class="about-editor abx-form" novalidate>
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <div class="abx-layout">
            <div class="abx-main">
                <section class="efx-card" aria-labelledby="abx-s1">
                    <header class="efx-card-head"><span class="efx-step">1</span><div><h2 id="abx-s1">Who we are</h2><p>The photo, heading and text visitors read first.</p></div></header>
                    <div class="abx-top">
                        <div class="<?= fc($errors, 'photo') ?> abx-photo">
                            <span class="abx-label">Photo</span>
                            <label class="abx-drop" for="photo">
                                <img src="../<?= e(site_about_photo()) ?>" alt="Current photo" id="photo-preview">
                                <span class="abx-drop-cta"><?= dash_icon('pencil', 14) ?> Change photo</span>
                            </label>
                            <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" data-adjust="4:3" class="abx-file">
                            <span class="file-note" id="photo-name">JPG, PNG or WebP, up to 5 MB. A wide photo looks best.</span>
                            <?php if ($saved['about_photo'] !== ''): ?>
                                <label class="check-row"><input type="checkbox" name="reset_photo" value="1"><span>Go back to the original photo</span></label>
                            <?php endif; ?>
                            <?php err($errors, 'photo'); ?>
                        </div>
                        <div class="form-stack">
                            <div class="<?= fc($errors, 'about_eyebrow') ?>">
                                <label for="about_eyebrow">Small heading <span class="opt">(optional)</span></label>
                                <input type="text" id="about_eyebrow" name="about_eyebrow" maxlength="60" value="<?= e($f['about_eyebrow']) ?>" data-pv="eyebrow">
                                <?php err($errors, 'about_eyebrow'); ?>
                            </div>
                            <div class="<?= fc($errors, 'about_title') ?>">
                                <label for="about_title">Heading</label>
                                <input type="text" id="about_title" name="about_title" maxlength="150" value="<?= e($f['about_title']) ?>" required data-pv="title">
                                <?php err($errors, 'about_title'); ?>
                            </div>
                        </div>
                    </div>
                    <div class="<?= fc($errors, 'about_body') ?>">
                        <label for="about_body">Text</label>
                        <textarea id="about_body" name="about_body" rows="7" maxlength="3000" required data-pv="body"><?= e($f['about_body']) ?></textarea>
                        <span class="file-note abx-row-note"><span>Leave an empty line between paragraphs.</span><span><span id="body-count"><?= mb_strlen((string)$f['about_body']) ?></span> / 3,000</span></span>
                        <?php err($errors, 'about_body'); ?>
                    </div>
                </section>

                <section class="efx-card" aria-labelledby="abx-s2">
                    <header class="efx-card-head"><span class="efx-step">2</span><div><h2 id="abx-s2">Contact</h2><p>Where to find the archdiocese office and how to reach it.</p></div></header>
                    <div class="<?= fc($errors, 'contact_address') ?>">
                        <label for="contact_address">Address</label>
                        <textarea id="contact_address" name="contact_address" rows="3" maxlength="300" required><?= e($f['contact_address']) ?></textarea>
                        <?php err($errors, 'contact_address'); ?>
                    </div>
                    <div class="pf-row">
                        <div class="<?= fc($errors, 'contact_phone') ?>">
                            <label for="contact_phone">Telephone <span class="opt">(optional)</span></label>
                            <input type="text" id="contact_phone" name="contact_phone" maxlength="100" value="<?= e($f['contact_phone']) ?>" data-pv="phone">
                            <?php err($errors, 'contact_phone'); ?>
                        </div>
                        <div class="<?= fc($errors, 'contact_fax') ?>">
                            <label for="contact_fax">Fax <span class="opt">(optional)</span></label>
                            <input type="text" id="contact_fax" name="contact_fax" maxlength="60" value="<?= e($f['contact_fax']) ?>">
                            <?php err($errors, 'contact_fax'); ?>
                        </div>
                    </div>
                    <div class="<?= fc($errors, 'contact_email') ?>">
                        <label for="contact_email">Email <span class="opt">(optional)</span></label>
                        <input type="email" id="contact_email" name="contact_email" maxlength="100" value="<?= e($f['contact_email']) ?>" data-pv="email">
                        <?php err($errors, 'contact_email'); ?>
                    </div>
                    <div class="<?= fc($errors, 'map_query') ?>">
                        <label for="map_query">Map location <span class="opt">(what Google Maps searches for)</span></label>
                        <div class="abx-map-row">
                            <input type="text" id="map_query" name="map_query" maxlength="300" value="<?= e($f['map_query']) ?>">
                            <a class="ctx-btn" id="map-test" href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($f['map_query'] ?: $f['contact_address'])) ?>" target="_blank" rel="noopener"><?= dash_icon('globe', 14) ?> Check on map</a>
                        </div>
                        <span class="file-note">A place name or full address. Leave it empty to use the address above. Use Check on map to make sure it finds the right place.</span>
                        <?php err($errors, 'map_query'); ?>
                    </div>
                </section>
            </div>

            <aside class="efx-side abx-side" aria-label="Preview">
                <p class="efx-side-k">Preview on the site</p>
                <article class="abx-prev">
                    <img src="../<?= e(site_about_photo()) ?>" alt="" id="pv-photo">
                    <div>
                        <small id="pv-eyebrow"><?= e($f['about_eyebrow']) ?></small>
                        <h3 id="pv-title"><?= e($f['about_title']) ?></h3>
                        <p id="pv-body"><?= e(mb_strimwidth($firstPara, 0, 220, '…')) ?></p>
                    </div>
                </article>
                <div class="abx-foot-pv">
                    <p class="efx-side-k">Footer of every page</p>
                    <span>Tel <b id="pv-phone"><?= e($f['contact_phone'] ?: '—') ?></b></span>
                    <span>Email <b id="pv-email"><?= e($f['contact_email'] ?: '—') ?></b></span>
                </div>
            </aside>
        </div>

        <div class="efx-bar">
            <p><?= dash_icon('globe', 14) ?> Changes show on the public site as soon as you save.</p>
            <div>
                <a href="../index.php#about" class="efx-cancel">Cancel</a>
                <button type="submit" class="efx-save"><?= dash_icon('pencil', 15) ?> Save changes</button>
            </div>
        </div>
    </form>
</div>
<script>
(function () {
    // Show the chosen photo straight away, in the form and the preview.
    var photo = document.getElementById('photo');
    photo.addEventListener('change', function () {
        var file = this.files[0];
        if (file && file.type.indexOf('image/') === 0) {
            var url = URL.createObjectURL(file);
            document.getElementById('photo-preview').src = url; document.getElementById('pv-photo').src = url;
            document.getElementById('photo-name').textContent = 'New photo: ' + file.name + ' (saved when you press Save changes)';
        }
    });
    // The preview follows what is typed.
    var $ = function (id) { return document.getElementById(id); };
    document.querySelectorAll('[data-pv]').forEach(function (el) {
        el.addEventListener('input', function () {
            var k = el.dataset.pv, v = el.value.trim();
            if (k === 'body') { var first = v.split(/\n\s*\n/)[0] || ''; $('pv-body').textContent = first.length > 220 ? first.slice(0, 219) + '…' : first; $('body-count').textContent = el.value.length; }
            else $('pv-' + k).textContent = v || (k === 'phone' || k === 'email' ? '—' : '');
        });
    });
    // "Check on map" searches for what is in the box now.
    var map = $('map_query'), addr = $('contact_address'), test = $('map-test');
    function upd() { test.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(map.value.trim() || addr.value.trim()); }
    map.addEventListener('input', upd); addr.addEventListener('input', upd);
})();
</script>
<?php include __DIR__ . '/../includes/dashboard_footer.php'; ?>
