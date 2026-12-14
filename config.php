<?php
// ==========================================================
// config.php - Konfigurasi PostgreSQL, Session, RBAC 3-Peran,
// Audit Log, Shift Kasir & Notifikasi Lonceng
// ==========================================================

date_default_timezone_set('Asia/Makassar');

// Detect the application URL from the web document root.
$root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: __DIR__;
$root = rtrim(str_replace('\\', '/', $root), '/');
$app = str_replace('\\', '/', __DIR__);
$base = ($app === $root || strpos($app, $root . '/') === 0) ? substr($app, strlen($root)) : '';
define('BASE_URL', getenv('VERCEL') ? '' : (getenv('BASE_URL') !== false ? rtrim(getenv('BASE_URL'), '/') : $base));
define('UPLOAD_DIR', __DIR__ . '/uploads');

function get_db(bool $jsonOnError = false): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    try {
        $url = parse_url(getenv('DATABASE_URL') ?: '');
        if (!$url || empty($url['host']) || empty($url['user'])) { throw new RuntimeException('DATABASE_URL missing'); }
        $dsn = 'pgsql:host=' . $url['host'] . ';port=' . ($url['port'] ?? 5432) . ';dbname=' . rawurldecode(ltrim($url['path'] ?? '/postgres', '/')) . ';sslmode=require';
        $pdo = new PDO($dsn, rawurldecode($url['user']), rawurldecode($url['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => true]);
        ensure_default_users($pdo);
    } catch (Throwable $e) {
        $pdo = null;
        error_log('Fimura database error: ' . get_class($e) . ' code ' . $e->getCode());
        $message = 'Koneksi Supabase gagal. Periksa DATABASE_URL dan ekstensi PDO PostgreSQL.';
        if ($jsonOnError) { json_response(['ok'=>false,'message'=>$message], 500); }
        http_response_code(500); die($message);
    }
    return $pdo;
}

function ensure_default_users(PDO $pdo): void
{
    $accounts = [];
    $secret = getenv('OWNER_PASSWORD');
    if ($secret && strlen($secret) >= 12) { $accounts[] = ['Owner', getenv('OWNER_EMAIL') ?: 'owner@fimuracafe.id', $secret, 'owner', 'Fleksibel', '08:00 - 22:00']; }
    $chk = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $ins = $pdo->prepare('
        INSERT INTO users (name, email, password_hash, pass_ref, role, shift_type, shift_hours, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1) ON CONFLICT (email) DO NOTHING
    ');
    foreach ($accounts as [$name, $email, $plain, $role, $shiftType, $shiftHours]) {
        $chk->execute([$email]);
        if (!$chk->fetch()) {
            $ins->execute([$name, $email, password_hash($plain, PASSWORD_DEFAULT), null, $role, $shiftType, $shiftHours]);
        }
    }

}

function log_activity(
    PDO $pdo,
    ?array $user,
    string $actionType,
    string $description,
    string $targetCode = '',
    string $severity = 'info'
): void {
    $uid = $user['id'] ?? null;
    $uname = $user['name'] ?? 'Sistem / Pelanggan';
    $urole = $user['role'] ?? 'publik';
    $shiftLabel = !empty($user['shift_type']) ? ('Shift ' . $user['shift_type']) : '-';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    try {
        $stmt = $pdo->prepare('
            INSERT INTO activity_logs (user_id, user_name, user_role, shift_label, action_type, target_code, description, severity, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([$uid, $uname, $urole, $shiftLabel, $actionType, $targetCode, $description, $severity, $ip]);
    } catch (Throwable $e) {
        // Jangan menggagalkan transaksi utama jika logging gagal
    }
}

function create_notification(
    PDO $pdo,
    string $targetRoles,
    string $title,
    string $message,
    string $link = '/dashboard/index.php',
    string $type = 'info'
): void {
    try {
        $stmt = $pdo->prepare('
            INSERT INTO notifications (target_roles, title, message, link, type, is_read)
            VALUES (?, ?, ?, ?, ?, 0)
        ');
        $stmt->execute([$targetRoles, $title, $message, $link, $type]);
    } catch (Throwable $e) {
        // Abaikan error minor notifikasi
    }
}

function get_active_shift(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM shift_sessions WHERE user_id = ? AND status = 'Aktif' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function role_label(string $role): string
{
    if ($role === 'owner') {
        return 'Pemilik Cafe';
    }
    if ($role === 'admin') {
        return 'Admin';
    }
    if ($role === 'kasir') {
        return 'Kasir';
    }
    return ucfirst($role);
}

function role_badge_class(string $role): string
{
    if ($role === 'owner') {
        return 'b-owner';
    }
    if ($role === 'admin') {
        return 'b-amber';
    }
    if ($role === 'kasir') {
        return 'b-blue';
    }
    return 'b-muted';
}

function e($str): string
{
    return htmlspecialchars((string)($str ?? ''), ENT_QUOTES, 'UTF-8');
}

function rp($num): string
{
    $n = (int)$num;
    $prefix = $n < 0 ? '-Rp ' : 'Rp ';
    return $prefix . number_format(abs($n), 0, ',', '.');
}

function calc_reservation_fee(int $guestCount): array
{
    $guests = max(1, $guestCount);
    $total = max(30000, $guests * 15000);
    $dp = (int)floor($total / 2);
    $remaining = $total - $dp;
    return ['total' => $total, 'dp' => $dp, 'remaining' => $remaining];
}

function default_event_image(string $category): string
{
    if ($category === 'Live Music') {
        return 'event_livemusic.jpg';
    }
    if ($category === 'Workshop') {
        return 'event_workshop.jpg';
    }
    return 'event_diskusi.jpg';
}

function user_shift_scope(array $user): ?string
{
    if (($user['role'] ?? '') === 'owner') {
        return null;
    }
    $st = $user['shift_type'] ?? '';
    return in_array($st, ['Pagi', 'Malam'], true) ? $st : null;
}

function shift_label_from_time(?string $timeOrDatetime): string
{
    if (!$timeOrDatetime) {
        return 'Pagi';
    }
    $t = trim($timeOrDatetime);
    if (strlen($t) > 8 && strpos($t, ' ') !== false) {
        $parts = explode(' ', $t);
        $t = end($parts);
    }
    return strcmp(substr($t, 0, 8), '15:00:00') < 0 ? 'Pagi' : 'Malam';
}

function shift_hours_label(?string $shift): string
{
    if ($shift === 'Pagi') {
        return '08:00 - 15:00';
    }
    if ($shift === 'Malam') {
        return '15:00 - 22:00';
    }
    return '08:00 - 22:00';
}

function sql_order_shift_cond(?string $shift, string $orderAlias = 'o', ?string $resAlias = null): string
{
    $expr = $resAlias
        ? "COALESCE({$resAlias}.reservation_time, CAST({$orderAlias}.created_at AS time))"
        : "CAST({$orderAlias}.created_at AS time)";
    if ($shift === 'Pagi') {
        return " AND {$expr} < '15:00:00'";
    }
    if ($shift === 'Malam') {
        return " AND {$expr} >= '15:00:00'";
    }
    return '';
}

function sql_res_shift_cond(?string $shift, string $resAlias = 'r'): string
{
    if ($shift === 'Pagi') {
        return " AND {$resAlias}.reservation_time < '15:00:00'";
    }
    if ($shift === 'Malam') {
        return " AND {$resAlias}.reservation_time >= '15:00:00'";
    }
    return '';
}

function badge_class(string $status): string
{
    $map = [
        'Kosong' => 'b-green', 'Check-in' => 'b-green', 'Siap' => 'b-green', 'Lunas' => 'b-green', 'Aktif' => 'b-green', 'Sesuai' => 'b-green',
        'Disetujui' => 'b-blue', 'Diproses' => 'b-blue', 'Live Music' => 'b-blue', 'Pagi' => 'b-blue', 'DP Lunas' => 'b-blue',
        'Menunggu' => 'b-amber', 'Dipesan' => 'b-amber', 'Diterima' => 'b-amber', 'Menunggu Verifikasi' => 'b-amber', 'Menunggu Verifikasi DP' => 'b-amber', 'Workshop' => 'b-amber', 'Malam' => 'b-amber', 'warning' => 'b-amber',
        'Terisi' => 'b-red', 'Batal' => 'b-red', 'Batal (Tidak Hadir)' => 'b-red', 'Ditolak' => 'b-red', 'Belum Bayar' => 'b-red', 'Belum DP' => 'b-red', 'Selisih' => 'b-red', 'danger' => 'b-red',
        'Selesai' => 'b-muted', 'Event Spesial' => 'b-owner', 'info' => 'b-muted',
    ];
    return $map[$status] ?? 'b-muted';
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST ?: [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function upload_image_file(?array $file, string $prefix = 'img'): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 3 * 1024 * 1024) {
        throw new RuntimeException('Ukuran gambar maksimal 3 MB.');
    }
    $info = @getimagesize($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!$info || !isset($allowed[$info['mime']])) {
        throw new RuntimeException('Format gambar harus JPG, PNG, atau WEBP.');
    }
    if (getenv('VERCEL')) {
        $name = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$info['mime']];
        $pdo = get_db();
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_uploads (name VARCHAR(255) PRIMARY KEY, mime VARCHAR(80) NOT NULL, content TEXT NOT NULL)');
        $pdo->exec('ALTER TABLE app_uploads ENABLE ROW LEVEL SECURITY');
        $stmt = $pdo->prepare('INSERT INTO app_uploads (name,mime,content) VALUES (?,?,?)');
        $stmt->execute([$name, $info['mime'], base64_encode(file_get_contents($file['tmp_name']))]);
        return $name;
    }
    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }
    $name = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $allowed[$info['mime']];
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . '/' . $name)) {
        throw new RuntimeException('Gagal menyimpan file gambar.');
    }
    return $name;
}

function set_flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
}

function get_flash(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

/**
 * $allowedRoles: null (semua yang login), string ('owner' / 'admin'), atau array (['owner', 'admin']).
 * Catatan: jika dipanggil require_login('admin'), otomatis owner juga diizinkan (hak penuh pemilik).
 */
function require_login($allowedRoles = null): array
{
    if (empty($_SESSION['fimura_user'])) {
        set_flash('Silakan masuk terlebih dahulu untuk mengakses dashboard.', 'error');
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
    $user = $_SESSION['fimura_user'];

    // Sinkronkan profil & jadwal shift terbaru langsung dari database agar sidebar selalu up-to-date
    try {
        $pdoSync = get_db();
        $uStmt = $pdoSync->prepare('SELECT id, name, email, role, shift_type, shift_hours, is_active FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([(int)($user['id'] ?? 0)]);
        $freshUser = $uStmt->fetch();
        if (!$freshUser || (int)$freshUser['is_active'] !== 1) {
            unset($_SESSION['fimura_user']);
            set_flash('Sesi berakhir atau akun tidak aktif. Silakan masuk kembali.', 'error');
            header('Location: ' . BASE_URL . '/login.php');
            exit;
        }
        $user = [
            'id' => (int)$freshUser['id'],
            'name' => $freshUser['name'],
            'email' => $freshUser['email'],
            'role' => $freshUser['role'],
            'shift_type' => $freshUser['shift_type'] ?: 'Pagi',
            'shift_hours' => $freshUser['shift_hours'] ?: '08:00 - 15:00',
        ];
        $_SESSION['fimura_user'] = $user;
    } catch (Throwable $e) {
        // Gunakan data sesi jika sinkronisasi sementara tidak tersedia
    }

    if ($allowedRoles !== null) {
        if (is_string($allowedRoles)) {
            $roles = $allowedRoles === 'admin' ? ['owner', 'admin'] : [$allowedRoles];
        } else {
            $roles = (array)$allowedRoles;
        }
        if (!in_array($user['role'], $roles, true)) {
            set_flash('Akses ditolak. Peran Anda tidak memiliki izin membuka halaman tersebut.', 'error');
            header('Location: ' . BASE_URL . '/dashboard/index.php');
            exit;
        }
    }
    return $user;
}

function generate_next_code(PDO $pdo, string $table, string $column, string $prefix, int $pad = 3): string
{
    $sql = "SELECT COALESCE(MAX(CAST(regexp_replace({$column}, '^.*-', '') AS integer)), 0) FROM {$table} WHERE {$column} LIKE ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$prefix . '-%']);
    $next = ((int)$stmt->fetchColumn()) + 1;

    while (true) {
        $candidate = $prefix . '-' . str_pad((string)$next, $pad, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $chk->execute([$candidate]);
        if ((int)$chk->fetchColumn() === 0) {
            return $candidate;
        }
        $next++;
    }
}

function slugify(string $text): string
{
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-') ?: 'kategori';
}
if (session_status() === PHP_SESSION_NONE && !defined('FIMURA_MEDIA')) {
    if (getenv('VERCEL')) {
        require_once __DIR__ . '/session-db.php';
        session_set_save_handler(new FimuraSession(get_db()), true);
        session_set_cookie_params(['path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax']);
        ini_set('session.use_strict_mode', '1');
    }
    session_start();
}
