<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\IndianStates;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Install\Installer;
use ManasFresh\Install\Migrator;

SecurityHeaders::send();
header('Cache-Control: no-store, no-cache, must-revalidate, private');

// Once installed, /install/ MUST return 404
if (Config::isInstalled()) {
    http_response_code(404);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>';
    exit;
}

Session::start(Session::INSTALL);
$csrfToken = Csrf::token();
$error = null;
$info = null;

// Setup token gate
$tokenVerified = (bool) Session::get('install_token_ok', false);
if (!$tokenVerified) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify_token') {
        Csrf::assertValidFromForm();
        $provided = (string) ($_POST['setup_token'] ?? '');
        if (Installer::verifySetupToken($provided)) {
            Session::regenerate();
            Session::set('install_token_ok', true);
            Session::set('install_step', 1);
            $tokenVerified = true;
        } else {
            $error = 'Invalid setup token. Check MANASFRESH_SETUP_TOKEN env var or private setup-token.txt.';
        }
    }
}

$step = $tokenVerified ? max(1, min(6, (int) ($_GET['step'] ?? Session::get('install_step', 1)))) : 0;

if ($tokenVerified && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::assertValidFromForm();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'step1_continue') {
            $req = Installer::checkRequirements();
            if (!$req['ok']) {
                throw new RuntimeException('Resolve all blocking requirement errors before continuing.');
            }
            Session::set('install_step', 2);
            header('Location: ?step=2');
            exit;
        }

        if ($action === 'step2_db') {
            $host = trim((string) ($_POST['db_host'] ?? '127.0.0.1'));
            $port = max(1, min(65535, (int) ($_POST['db_port'] ?? 3306)));
            $name = trim((string) ($_POST['db_name'] ?? ''));
            $user = trim((string) ($_POST['db_user'] ?? ''));
            $pass = (string) ($_POST['db_pass'] ?? '');
            $env = in_array((string) ($_POST['app_env'] ?? 'production'), ['production', 'staging', 'development'], true)
                ? (string) $_POST['app_env']
                : 'production';
            $baseUrl = Installer::validateBaseUrl((string) ($_POST['base_url'] ?? ''), $env);
            $trustedRaw = trim((string) ($_POST['trusted_proxies'] ?? ''));
            $trusted = $trustedRaw !== '' ? array_values(array_filter(array_map('trim', explode(',', $trustedRaw)))) : [];

            if ($name === '' || $user === '') {
                throw new RuntimeException('Database name and username are required.');
            }

            try {
                $pdo = Database::createConnection($host, $port, $name, $user, $pass);
                $pdo->query('SELECT 1');
            } catch (Throwable) {
                throw new RuntimeException('Could not connect to database. Verify host, port, database name, username, and password.');
            }

            Session::set('install_db', [
                'host' => $host,
                'port' => $port,
                'name' => $name,
                'user' => $user,
                'pass' => $pass,
                'charset' => 'utf8mb4',
            ]);
            Session::set('install_app', [
                'env' => $env,
                'base_url' => $baseUrl,
                'base_path' => Config::extractBasePathFromUrl($baseUrl),
                'trusted_proxies' => $trusted,
            ]);
            Session::set('install_step', 3);
            header('Location: ?step=3');
            exit;
        }

        if ($action === 'step3_schema') {
            $db = Session::get('install_db');
            if (!is_array($db)) {
                throw new RuntimeException('Complete Step 2 (Database) first.');
            }
            $pdo = Database::createConnection($db['host'], (int) $db['port'], $db['name'], $db['user'], $db['pass']);
            $counts = Migrator::installFreshSchemaAndSeed($pdo, $db['name']);
            Migrator::runPendingMigrations($pdo);
            Session::set('install_schema_done', $counts);
            Session::set('install_step', 4);
            header('Location: ?step=4');
            exit;
        }

        if ($action === 'step4_admin') {
            $db = Session::get('install_db');
            if (!is_array($db)) {
                throw new RuntimeException('Complete Step 2 first.');
            }
            $pdo = Database::createConnection($db['host'], (int) $db['port'], $db['name'], $db['user'], $db['pass']);
            Installer::createAdmin($pdo, [
                'name' => (string) ($_POST['admin_name'] ?? ''),
                'email' => (string) ($_POST['admin_email'] ?? ''),
                'phone' => (string) ($_POST['admin_phone'] ?? ''),
                'password' => (string) ($_POST['admin_password'] ?? ''),
            ]);
            Session::set('install_step', 5);
            header('Location: ?step=5');
            exit;
        }

        if ($action === 'step5_settings') {
            $db = Session::get('install_db');
            $app = Session::get('install_app');
            if (!is_array($db) || !is_array($app)) {
                throw new RuntimeException('Complete earlier steps first.');
            }
            $pdo = Database::createConnection($db['host'], (int) $db['port'], $db['name'], $db['user'], $db['pass']);
            $secretKey = Installer::applyStoreSettings($pdo, $_POST, $app['env'], $app['base_url']);
            $app['secret_key'] = $secretKey;
            $app['timezone'] = (string) ($_POST['timezone'] ?? 'Asia/Kolkata');
            $app['debug'] = ($app['env'] === 'development');
            Session::set('install_app', $app);
            Session::set('install_step', 6);
            header('Location: ?step=6');
            exit;
        }

        if ($action === 'step6_finish') {
            $db = Session::get('install_db');
            $app = Session::get('install_app');
            if (!is_array($db) || !is_array($app) || empty($app['secret_key'])) {
                throw new RuntimeException('Complete Steps 1–5 before finishing.');
            }
            $pdo = Database::createConnection($db['host'], (int) $db['port'], $db['name'], $db['user'], $db['pass']);
            $verify = Installer::verifyInstallation($pdo, $db['name']);
            if (!$verify['ok']) {
                throw new RuntimeException('Verification checks failed. Resolve issues before finishing.');
            }

            $config = [
                'db' => $db,
                'app' => $app,
                'paths' => ['private_dir' => Config::privateDir()],
                'installed_at' => Time::nowUtc()->format('Y-m-d\TH:i:s\Z'),
                'schema_version' => 3,
            ];
            Installer::finalizeInstallLock($config);
            Session::clear();
            header('Location: ' . Url::to('admin/login.php?installed=1'));
            exit;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$reqResult = ($step === 1) ? Installer::checkRequirements() : null;
$triggerPerm = null;
$verifyResult = null;
$savedDb = Session::get('install_db');
$savedApp = Session::get('install_app');

if ($step === 3 && is_array($savedDb)) {
    try {
        $pdoTmp = Database::createConnection($savedDb['host'], (int) $savedDb['port'], $savedDb['name'], $savedDb['user'], $savedDb['pass']);
        $triggerPerm = Migrator::checkTriggerPermission($pdoTmp);
    } catch (Throwable $e) {
        $error = $error ?? $e->getMessage();
    }
}

if ($step === 6 && is_array($savedDb)) {
    try {
        $pdoTmp = Database::createConnection($savedDb['host'], (int) $savedDb['port'], $savedDb['name'], $savedDb['user'], $savedDb['pass']);
        $verifyResult = Installer::verifyInstallation($pdoTmp, $savedDb['name']);
    } catch (Throwable $e) {
        $error = $error ?? $e->getMessage();
    }
}

$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ManasFresh Installer</title>
    <link rel="stylesheet" href="<?= $e(Url::asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= $e(Url::asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <style>
        body { background: #f4f1ea; color: #1d2b22; font-family: system-ui, -apple-system, sans-serif; }
        .install-card { max-width: 780px; margin: 40px auto; background: #fff; border-radius: 16px; box-shadow: 0 12px 32px rgba(29,43,34,.08); overflow: hidden; border: 1px solid #e4dfd3; }
        .install-head { background: #264933; color: #fff; padding: 24px 32px; }
        .step-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: .8rem; background: rgba(255,255,255,.15); margin-right: 4px; }
        .step-pill.active { background: #e8b85d; color: #1d2b22; font-weight: 600; }
        .btn-forest { background: #264933; border-color: #264933; color: #fff; }
        .btn-forest:hover { background: #1d3928; color: #fff; }
    </style>
</head>
<body>
<div class="container">
    <div class="install-card">
        <div class="install-head">
            <h1 class="h4 mb-2"><i class="bi bi-leaf me-2"></i>ManasFresh Setup Wizard</h1>
            <?php if ($tokenVerified): ?>
                <div class="mt-2">
                    <?php foreach ([1=>'Requirements',2=>'Database',3=>'Schema',4=>'Admin',5=>'Settings',6=>'Finish'] as $n => $lbl): ?>
                        <span class="step-pill <?= $step === $n ? 'active' : '' ?>"><?= $n ?>. <?= $e($lbl) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="mb-0 small opacity-75">Enter your setup token to begin installation.</p>
            <?php endif; ?>
        </div>
        <div class="p-4 p-md-5">
            <?php if ($error): ?>
                <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i><?= $e($error) ?></div>
            <?php endif; ?>

            <?php if (!$tokenVerified): ?>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="verify_token">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="setup_token">Setup Token</label>
                        <input type="password" class="form-control form-control-lg" id="setup_token" name="setup_token" required autocomplete="off" placeholder="From MANASFRESH_SETUP_TOKEN or setup-token.txt">
                        <div class="form-text">Private directory: <code><?= $e(Config::privateDir()) ?></code></div>
                    </div>
                    <button type="submit" class="btn btn-forest btn-lg px-4">Verify &amp; Continue</button>
                </form>

            <?php elseif ($step === 1 && $reqResult !== null): ?>
                <h2 class="h5 mb-3">Step 1: System Requirements</h2>
                <div class="list-group mb-4">
                    <?php foreach ($reqResult['checks'] as $c): ?>
                        <div class="list-group-item d-flex justify-content-between align-items-center">
                            <span><?= $e($c['label']) ?></span>
                            <span class="badge <?= $c['status'] === 'ok' ? 'bg-success' : 'bg-danger' ?>"><?= $e($c['detail']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step1_continue">
                    <button type="submit" class="btn btn-forest px-4" <?= !$reqResult['ok'] ? 'disabled' : '' ?>>Continue to Database</button>
                </form>

            <?php elseif ($step === 2): ?>
                <h2 class="h5 mb-3">Step 2: Database &amp; Canonical URL</h2>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step2_db">
                    <div class="row g-3">
                        <div class="col-md-8"><label class="form-label">DB Host</label><input class="form-control" name="db_host" value="<?= $e($savedDb['host'] ?? '127.0.0.1') ?>" required></div>
                        <div class="col-md-4"><label class="form-label">DB Port</label><input class="form-control" type="number" name="db_port" value="<?= $e($savedDb['port'] ?? 3306) ?>" required></div>
                        <div class="col-md-6"><label class="form-label">Database Name</label><input class="form-control" name="db_name" value="<?= $e($savedDb['name'] ?? '') ?>" required></div>
                        <div class="col-md-6"><label class="form-label">Database User</label><input class="form-control" name="db_user" value="<?= $e($savedDb['user'] ?? '') ?>" required></div>
                        <div class="col-md-12"><label class="form-label">Database Password</label><input class="form-control" type="password" name="db_pass" autocomplete="off"></div>
                        <div class="col-md-8"><label class="form-label">Canonical Base URL</label><input class="form-control" name="base_url" value="<?= $e($savedApp['base_url'] ?? 'http://localhost') ?>" placeholder="https://manasfresh.in" required></div>
                        <div class="col-md-4">
                            <label class="form-label">Environment</label>
                            <select class="form-select" name="app_env">
                                <?php foreach (['production', 'staging', 'development'] as $ev): ?>
                                    <option value="<?= $ev ?>" <?= ($savedApp['env'] ?? 'production') === $ev ? 'selected' : '' ?>><?= ucfirst($ev) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12"><label class="form-label">Trusted Proxies (optional CIDR list, comma-separated)</label><input class="form-control" name="trusted_proxies" value="<?= $e(implode(', ', $savedApp['trusted_proxies'] ?? [])) ?>" placeholder="127.0.0.1, 10.0.0.0/8"></div>
                    </div>
                    <div class="mt-4"><button type="submit" class="btn btn-forest px-4">Test Connection &amp; Continue</button></div>
                </form>

            <?php elseif ($step === 3): ?>
                <h2 class="h5 mb-3">Step 3: Database Schema &amp; Seed</h2>
                <p class="text-muted">Installs 23 tables, 2 append-only wallet triggers, and base seed data. Resumes safely if interrupted.</p>
                <?php if ($triggerPerm !== null && !$triggerPerm['ok']): ?>
                    <div class="alert alert-warning">
                        <strong>Trigger Permission Warning:</strong> <?= $e($triggerPerm['message']) ?>
                    </div>
                <?php endif; ?>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step3_schema">
                    <button type="submit" class="btn btn-forest px-4">Install Schema &amp; Seed</button>
                </form>

            <?php elseif ($step === 4): ?>
                <h2 class="h5 mb-3">Step 4: Administrator Account</h2>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step4_admin">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label">Full Name</label><input class="form-control" name="admin_name" required></div>
                        <div class="col-md-6"><label class="form-label">Email</label><input class="form-control" type="email" name="admin_email" required></div>
                        <div class="col-md-6"><label class="form-label">Mobile (+91)</label><input class="form-control" name="admin_phone" placeholder="+919876543210" required></div>
                        <div class="col-md-6"><label class="form-label">Strong Password (min 12 chars, letters + digits)</label><input class="form-control" type="password" name="admin_password" minlength="12" required autocomplete="new-password"></div>
                    </div>
                    <div class="mt-4"><button type="submit" class="btn btn-forest px-4">Create Admin &amp; Continue</button></div>
                </form>

            <?php elseif ($step === 5): ?>
                <h2 class="h5 mb-3">Step 5: Store, GST, Payments &amp; OTP</h2>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step5_settings">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label">Store Name</label><input class="form-control" name="site_name" value="ManasFresh" required></div>
                        <div class="col-md-6"><label class="form-label">Seller Legal Name</label><input class="form-control" name="seller_legal_name" value="ManasFresh Organics" required></div>
                        <div class="col-md-4">
                            <label class="form-label">Seller State</label>
                            <select class="form-select" name="seller_state_code" required>
                                <?php foreach (IndianStates::list() as $st): ?>
                                    <option value="<?= $e($st['code']) ?>" <?= $st['code'] === '27' ? 'selected' : '' ?>><?= $e($st['code'] . ' — ' . $st['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label">Seller GSTIN (optional)</label><input class="form-control" name="seller_gstin" maxlength="15" placeholder="27AAAAA0000A1Z5"></div>
                        <div class="col-md-4"><label class="form-label">Invoice Prefix (1–3 letters)</label><input class="form-control" name="invoice_prefix" value="MF" maxlength="3" required></div>
                        <div class="col-md-12"><label class="form-label">Seller Legal Address</label><input class="form-control" name="seller_address" required></div>
                        <div class="col-md-4"><label class="form-label">Timezone</label><input class="form-control" name="timezone" value="Asia/Kolkata" required></div>
                        <div class="col-md-4">
                            <label class="form-label">OTP Mode</label>
                            <select class="form-select" name="otp_mode">
                                <option value="disabled">Disabled</option>
                                <?php if (($savedApp['env'] ?? 'production') !== 'production'): ?>
                                    <option value="dummy">Dummy (dev only)</option>
                                <?php endif; ?>
                                <option value="sms_webhook">SMS Webhook</option>
                                <option value="firebase">Firebase Phone Auth</option>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label">Dummy OTP (dev, 6 digits)</label><input class="form-control" name="dummy_otp" maxlength="6" pattern="\d{6}" placeholder="123456"></div>
                        <div class="col-12"><hr class="my-1"><h3 class="h6 mb-0">Payment Methods &amp; Unmapped Pincodes</h3></div>
                        <div class="col-md-3 form-check ms-3"><input class="form-check-input" type="checkbox" name="wallet_enabled" value="1" id="w_en" checked><label class="form-check-label" for="w_en">Wallet</label></div>
                        <div class="col-md-3 form-check"><input class="form-check-input" type="checkbox" name="upi_enabled" value="1" id="u_en"><label class="form-check-label" for="u_en">UPI Manual</label></div>
                        <div class="col-md-3 form-check"><input class="form-check-input" type="checkbox" name="cod_enabled" value="1" id="c_en"><label class="form-check-label" for="c_en">COD</label></div>
                        <div class="col-md-2 form-check"><input class="form-check-input" type="checkbox" name="partial_advance_enabled" value="1" id="p_en"><label class="form-check-label" for="p_en">Partial Adv.</label></div>
                        <div class="col-md-6"><label class="form-label">UPI ID (required if UPI enabled)</label><input class="form-control" name="upi_id" placeholder="store@upi"></div>
                        <div class="col-md-6"><label class="form-label">UPI Payee Name</label><input class="form-control" name="upi_payee_name" placeholder="ManasFresh Organics"></div>
                        <div class="col-md-6"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="unmapped_pincode_prepaid" value="1" id="up_en" checked><label class="form-check-label" for="up_en">Allow prepaid for unmapped pincodes</label></div></div>
                        <div class="col-md-6">
                            <label class="form-label">Unmapped Pincode COD Policy</label>
                            <select class="form-select" name="unmapped_pincode_cod_policy">
                                <option value="none">none (prepaid only)</option>
                                <option value="advance_only">advance_only</option>
                                <option value="full">full</option>
                            </select>
                        </div>
                    </div>
                    <div class="mt-4"><button type="submit" class="btn btn-forest px-4">Save Settings &amp; Verify</button></div>
                </form>

            <?php elseif ($step === 6 && $verifyResult !== null): ?>
                <h2 class="h5 mb-3">Step 6: Verify &amp; Finalize</h2>
                <div class="list-group mb-4">
                    <?php foreach ($verifyResult['items'] as $it): ?>
                        <div class="list-group-item d-flex justify-content-between align-items-center">
                            <span><?= $e($it['label']) ?></span>
                            <span class="badge <?= $it['ok'] ? 'bg-success' : 'bg-danger' ?>"><?= $e($it['detail']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="small text-muted">Finishing writes the protected config file and <code>install.lock</code> (mode 0600). After that, <code>/install/</code> returns 404.</p>
                <form method="post">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="step6_finish">
                    <button type="submit" class="btn btn-forest btn-lg px-4" <?= !$verifyResult['ok'] ? 'disabled' : '' ?>>Finish Installation</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
