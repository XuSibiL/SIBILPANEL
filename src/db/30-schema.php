<?php
declare(strict_types=1);

/* 3) Database — same schema as the Python edition */

final class DB
{
    private static ?PDO $pdo = null;
    /* PDO SQLite versions differ: some do not report a transaction opened by
       raw `BEGIN IMMEDIATE` through PDO::inTransaction(). Track our own outer
       transaction so nested DB::tx()/db_tx() calls never issue a second BEGIN. */
    private static int $txDepth = 0;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $path = db_path();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        self::$pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 10,
        ]);
        self::$pdo->exec('PRAGMA journal_mode=WAL');
        self::$pdo->exec('PRAGMA busy_timeout=5000');
        return self::$pdo;
    }

    /** بستن اتصال — لازمهٔ جایگزینی فایل دیتابیس در بازگردانی بکاپ */
    public static function close(): void
    {
        self::$pdo = null;
        self::$txDepth = 0;
    }

    public static function q(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::q($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function val(string $sql, array $params = [], mixed $default = 0): mixed
    {
        $row = self::q($sql, $params)->fetch(PDO::FETCH_NUM);
        if ($row === false || $row[0] === null) {
            return $default;
        }
        return $row[0];
    }

    public static function exec(string $sql, array $params = []): int
    {
        self::q($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    /** تعداد ردیف‌هایی که UPDATE/DELETE واقعاً دست زده — برای قفل‌های اتمی */
    public static function update(string $sql, array $params = []): int
    {
        return self::q($sql, $params)->rowCount();
    }

    /**
     * تراکنش اتمی («START TRANSACTION … COMMIT») با قفل نوشتن.
     * در SQLite، BEGIN IMMEDIATE همان قفل انحصاری نوشتن را می‌گیرد؛ بنابراین
     * دو شارژ/کسر هم‌زمان (Race Condition) نمی‌توانند هر دو اعمال شوند.
     * اگر بدنه استثنا بدهد، همه‌چیز ROLLBACK می‌شود.
     */
    public static function tx(callable $body): mixed
    {
        $pdo = self::pdo();
        /* A raw SQLite BEGIN IMMEDIATE is not reported by inTransaction() on
           every supported PDO SQLite build. txDepth is therefore authoritative
           for transactions opened by this class; inTransaction still respects a
           caller-owned PDO transaction. */
        if (self::$txDepth > 0 || $pdo->inTransaction()) {
            return $body();       // تراکنش تودرتو لازم نیست
        }
        $pdo->exec('BEGIN IMMEDIATE');
        self::$txDepth = 1;
        try {
            $result = $body();
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $ex) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
            }
            throw $ex;
        } finally {
            self::$txDepth = 0;
        }
    }
}

/** میان‌بر تراکنش برای کدهای غیرشیءگرا */
function db_tx(callable $body): mixed
{
    return DB::tx($body);
}

const PANEL_SCHEMA = <<<SQL
CREATE TABLE IF NOT EXISTS users (
    tg_id        INTEGER PRIMARY KEY,
    name         TEXT,
    uname        TEXT,
    balance      INTEGER NOT NULL DEFAULT 0,
    referred_by  INTEGER,
    ref_paid     INTEGER NOT NULL DEFAULT 0,
    is_blocked   INTEGER NOT NULL DEFAULT 0,
    created_at   INTEGER NOT NULL,
    last_seen    INTEGER NOT NULL DEFAULT 0,
    phone            TEXT,
    discount_percent INTEGER NOT NULL DEFAULT 0,
    discount_until   INTEGER,
    deposit_count    INTEGER NOT NULL DEFAULT 0,
    ref_cash_paid    INTEGER NOT NULL DEFAULT 0,
    ref_reward_total INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS categories (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    name       TEXT    NOT NULL,
    emoji      TEXT    NOT NULL DEFAULT '🗂',
    note       TEXT,
    sort       INTEGER NOT NULL DEFAULT 0,
    active     INTEGER NOT NULL DEFAULT 1,
    created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS products (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    name           TEXT    NOT NULL,
    emoji          TEXT    NOT NULL DEFAULT '💎',
    category       TEXT    NOT NULL DEFAULT 'v2ray',
    category_id    INTEGER,
    role_id        INTEGER NOT NULL DEFAULT 0,
    group_ids      TEXT    NOT NULL DEFAULT '[]',
    max_users      INTEGER NOT NULL DEFAULT 10,
    device_limit   INTEGER NOT NULL DEFAULT 1,
    days           INTEGER NOT NULL DEFAULT 30,
    data_cap_gb    REAL    NOT NULL DEFAULT 0,
    per_gb_price   INTEGER NOT NULL DEFAULT 0,
    hourly_price   INTEGER NOT NULL DEFAULT 0,
    min_balance    INTEGER NOT NULL DEFAULT 0,
    /* پیش‌پرداخت اولیهٔ پنل (تومان) — 0 = بدون پیش‌پرداخت */
    prepaid_amount INTEGER NOT NULL DEFAULT 0,
    renew_price    INTEGER NOT NULL DEFAULT 0,
    slots_needed   INTEGER NOT NULL DEFAULT 1,
    panel_prefix   TEXT    NOT NULL DEFAULT '',
    template_id    INTEGER,
    note           TEXT,
    trial          INTEGER NOT NULL DEFAULT 0,
    active         INTEGER NOT NULL DEFAULT 1,
    sort           INTEGER NOT NULL DEFAULT 0,
    created_at     INTEGER NOT NULL,
    panel_id       INTEGER,
    sale_type      TEXT    NOT NULL DEFAULT 'metered',
    per_user_price INTEGER NOT NULL DEFAULT 0,
    min_users      INTEGER NOT NULL DEFAULT 1,
    /* legacy records retain their up-front model; new hourly products opt in explicitly. */
    unlimited_billing_mode TEXT NOT NULL DEFAULT 'legacy'
);

CREATE TABLE IF NOT EXISTS panels (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id           INTEGER NOT NULL,
    product_id      INTEGER NOT NULL,
    panel_admin_id  INTEGER,
    panel_username  TEXT NOT NULL UNIQUE,
    panel_password  TEXT,
    label           TEXT,
    max_users       INTEGER NOT NULL DEFAULT 0,
    device_limit    INTEGER NOT NULL DEFAULT 0,
    data_cap        INTEGER NOT NULL DEFAULT 0,
    expires_at      INTEGER,
    per_gb_price    INTEGER NOT NULL DEFAULT 0,
    hourly_price    INTEGER NOT NULL DEFAULT 0,
    min_balance     INTEGER NOT NULL DEFAULT 0,
    status          TEXT NOT NULL DEFAULT 'active',
    last_usage      INTEGER NOT NULL DEFAULT 0,
    last_meter_at   INTEGER NOT NULL DEFAULT 0,
    spent_total     INTEGER NOT NULL DEFAULT 0,
    suspended_at    INTEGER,
    order_id        INTEGER,
    created_at      INTEGER NOT NULL,
    pg_panel_id     INTEGER,
    is_trial        INTEGER NOT NULL DEFAULT 0,
    is_unlimited    INTEGER NOT NULL DEFAULT 0,
    unlimited_user_price INTEGER NOT NULL DEFAULT 0,
    unlimited_min_users  INTEGER NOT NULL DEFAULT 1,
    /* immutable sale snapshot: legacy stays unbilled, hourly is metered by unit rows. */
    unlimited_billing_mode TEXT NOT NULL DEFAULT 'legacy',
    hourly_paused   INTEGER NOT NULL DEFAULT 0,
    violation_until INTEGER,
    violation_count INTEGER NOT NULL DEFAULT 0,
    last_devices    INTEGER NOT NULL DEFAULT 0,
    last_hwid_limit INTEGER NOT NULL DEFAULT 0,
    last_users      INTEGER NOT NULL DEFAULT 0,
    last_synced_at  INTEGER NOT NULL DEFAULT 0,
    billing_start_at INTEGER NOT NULL DEFAULT 0,
    prepaid_amount  INTEGER NOT NULL DEFAULT 0,
    /* باقی‌ماندهٔ پیش‌پرداخت؛ اول از این کم می‌شود، بعد از کیف پول */
    prepaid_left    INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS pg_panels (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    name         TEXT    NOT NULL,
    url          TEXT    NOT NULL,
    username     TEXT    NOT NULL DEFAULT '',
    password     TEXT    NOT NULL DEFAULT '',
    api_key      TEXT    NOT NULL DEFAULT '',
    dashboard_path TEXT  NOT NULL DEFAULT '/dashboard/',
    note         TEXT,
    active       INTEGER NOT NULL DEFAULT 1,
    is_default   INTEGER NOT NULL DEFAULT 0,
    last_ok_at   INTEGER NOT NULL DEFAULT 0,
    last_error   TEXT,
    created_at   INTEGER NOT NULL,
    category_id  INTEGER
);


CREATE TABLE IF NOT EXISTS rb_roles (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id     INTEGER NOT NULL,
    name         TEXT    NOT NULL,
    role         TEXT    NOT NULL DEFAULT 'standard',
    permissions  TEXT    NOT NULL DEFAULT '[]',
    services     TEXT    NOT NULL DEFAULT '[]',
    users_limit  INTEGER NOT NULL DEFAULT 0,
    speed_limit  INTEGER NOT NULL DEFAULT 0,
    ip_limit     INTEGER NOT NULL DEFAULT 0,
    note         TEXT,
    active       INTEGER NOT NULL DEFAULT 1,
    created_at   INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS slots (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id      INTEGER NOT NULL,
    count      INTEGER NOT NULL DEFAULT 1,
    expires_at INTEGER,
    created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS orders (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id       INTEGER NOT NULL,
    kind        TEXT    NOT NULL,
    product_id  INTEGER,
    panel_id    INTEGER,
    price       INTEGER NOT NULL,
    discount    INTEGER NOT NULL DEFAULT 0,
    payable     INTEGER NOT NULL,
    status      TEXT    NOT NULL DEFAULT 'pending',
    ref         TEXT    NOT NULL,
    payload     TEXT,
    error       TEXT,
    created_at  INTEGER NOT NULL,
    paid_at     INTEGER
);

CREATE INDEX IF NOT EXISTS orders_trial_quota_idx
    ON orders(tg_id, kind, status, created_at, id);

CREATE TABLE IF NOT EXISTS receipts (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id    INTEGER NOT NULL,
    tg_id       INTEGER NOT NULL,
    amount      INTEGER NOT NULL,
    photo_id    TEXT,
    ref         TEXT,
    status      TEXT NOT NULL DEFAULT 'pending',
    note        TEXT,
    created_at  INTEGER NOT NULL,
    reviewed_by INTEGER,
    reviewed_at INTEGER,
    card_chat   TEXT,
    card_msg    INTEGER
);

/* هر رسید برای هر مسئول مالی یک کارت خصوصی دارد؛ تا پس از تأیید، همهٔ
   کارت‌ها (نه فقط اولین نفر) بسته و وضعیتشان یکسان شود. */
CREATE TABLE IF NOT EXISTS receipt_cards (
    receipt_id   INTEGER NOT NULL,
    chat_id      TEXT    NOT NULL,
    message_id   INTEGER NOT NULL,
    content_type TEXT    NOT NULL DEFAULT 'photo',
    PRIMARY KEY (receipt_id, chat_id, message_id)
);
CREATE INDEX IF NOT EXISTS receipt_cards_receipt_idx ON receipt_cards(receipt_id);

CREATE TABLE IF NOT EXISTS payments (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id    INTEGER NOT NULL,
    tg_id       INTEGER NOT NULL,
    method      TEXT    NOT NULL,
    amount      INTEGER NOT NULL,
    authority   TEXT,
    status      TEXT    NOT NULL DEFAULT 'unpaid',
    ref         TEXT,
    payload     TEXT,
    created_at  INTEGER NOT NULL,
    paid_at     INTEGER
);

CREATE INDEX IF NOT EXISTS idx_payments_order ON payments(order_id);
CREATE INDEX IF NOT EXISTS idx_payments_auth  ON payments(authority);

CREATE TABLE IF NOT EXISTS wallet_tx (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id      INTEGER NOT NULL,
    amount     INTEGER NOT NULL,
    kind       TEXT    NOT NULL,
    ref        TEXT,
    note       TEXT,
    balance    INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS wallet_balance_events (
 id INTEGER PRIMARY KEY AUTOINCREMENT, tg_id INTEGER NOT NULL,
 old_balance INTEGER NOT NULL, new_balance INTEGER NOT NULL, created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS wallet_panel_work (
 panel_id INTEGER PRIMARY KEY, generation INTEGER NOT NULL DEFAULT 1,
 due_at INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS wallet_panel_work_due ON wallet_panel_work(due_at,panel_id);
CREATE TABLE IF NOT EXISTS wallet_low_notices (
 id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER NOT NULL, tg_id INTEGER NOT NULL,
 threshold INTEGER NOT NULL, state TEXT NOT NULL DEFAULT 'pending', created_at INTEGER NOT NULL,
 UNIQUE(event_id,threshold)
);
CREATE INDEX IF NOT EXISTS wallet_low_notices_pending ON wallet_low_notices(state,id);

CREATE TABLE IF NOT EXISTS usage_charges (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id   INTEGER NOT NULL,
    tg_id      INTEGER NOT NULL,
    bytes      INTEGER NOT NULL DEFAULT 0,
    hours      REAL    NOT NULL DEFAULT 0,
    amount     INTEGER NOT NULL DEFAULT 0,
    kind       TEXT    NOT NULL DEFAULT 'usage',
    created_at INTEGER NOT NULL
);

CREATE INDEX IF NOT EXISTS wallet_usage_window ON usage_charges(tg_id,created_at);

/* Historical v3.18.6 capacity-clock records are retained for audit only.
   v3.18.7 deactivates them and uses the per-client live-minute ledger below. */
CREATE TABLE IF NOT EXISTS unlimited_billing_units (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id        INTEGER NOT NULL,
    source_order_id INTEGER,
    component       TEXT NOT NULL DEFAULT 'users',
    units           INTEGER NOT NULL DEFAULT 0,
    hourly_price    INTEGER NOT NULL DEFAULT 0,
    paid_until      INTEGER NOT NULL DEFAULT 0,
    active          INTEGER NOT NULL DEFAULT 1,
    created_at      INTEGER NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_billing_source_component_uq
    ON unlimited_billing_units(panel_id, source_order_id, component);
CREATE INDEX IF NOT EXISTS unlimited_billing_due_idx
    ON unlimited_billing_units(panel_id, active, paid_until);

/* v3.18.7 — minute-granular, per-client live-connection ledger for unlimited
   panels. A row is written only after the PasarGuard node online-IP endpoint
   proves an active connection; absence/errors never synthesize an active minute. */
CREATE TABLE IF NOT EXISTS unlimited_online_minutes (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id        INTEGER NOT NULL,
    client_id       INTEGER NOT NULL,
    client_username TEXT    NOT NULL DEFAULT '',
    minute_at       INTEGER NOT NULL,
    connections     INTEGER NOT NULL DEFAULT 0,
    sampled_at      INTEGER NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_online_minute_uq
    ON unlimited_online_minutes(panel_id, client_id, minute_at);
CREATE INDEX IF NOT EXISTS unlimited_online_minute_hour_idx
    ON unlimited_online_minutes(panel_id, minute_at);

/* Remainder is numerator/60 of one toman. Keeping it per sold panel makes
   odd rates (for example 750 toman/hour = 12.5 toman/minute) exact over time
   without rounding every connected minute upward. */
CREATE TABLE IF NOT EXISTS unlimited_online_billing_state (
    panel_id          INTEGER PRIMARY KEY,
    remainder_numerator INTEGER NOT NULL DEFAULT 0,
    updated_at        INTEGER NOT NULL DEFAULT 0
);

/* Exactly one settlement row per panel/hour. Pending rows retain the exact
   computed amount when a wallet is short, and are retried before later hours. */
CREATE TABLE IF NOT EXISTS unlimited_online_settlements (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id          INTEGER NOT NULL,
    hour_at           INTEGER NOT NULL,
    hourly_price      INTEGER NOT NULL,
    active_minutes    INTEGER NOT NULL DEFAULT 0,
    active_clients    INTEGER NOT NULL DEFAULT 0,
    amount            INTEGER NOT NULL DEFAULT 0,
    remainder_before  INTEGER NOT NULL DEFAULT 0,
    remainder_after   INTEGER NOT NULL DEFAULT 0,
    status            TEXT    NOT NULL DEFAULT 'pending',
    created_at        INTEGER NOT NULL,
    settled_at        INTEGER NOT NULL DEFAULT 0,
    reported_at       INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_online_settlement_hour_uq
    ON unlimited_online_settlements(panel_id, hour_at);
CREATE INDEX IF NOT EXISTS unlimited_online_settlement_status_idx
    ON unlimited_online_settlements(panel_id, status, hour_at);

/* v3.19.1 — موتور ساعتیِ «فقط کاربران فعال» (خواستهٔ مالک).
   seen: هر کاربر در هر ساعت فقط یک بار «آنلاین دیده شد» ثبت می‌شود.
   user_hourly: اسنپ‌شات سلامت هر کاربر در آن ساعت (کارت PDF از همین ساخته می‌شود).
   settlements: یک ردیف برای هر پنل در هر ساعت — تضمین می‌کند یک ساعت دو بار کسر نشود. */
CREATE TABLE IF NOT EXISTS unlimited_hour_seen (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id        INTEGER NOT NULL,
    client_id       INTEGER NOT NULL,
    client_username TEXT    NOT NULL DEFAULT '',
    window_at       INTEGER NOT NULL,
    first_seen_at   INTEGER NOT NULL DEFAULT 0,
    last_seen_at    INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_hour_seen_uq
    ON unlimited_hour_seen(panel_id, client_id, window_at);
CREATE INDEX IF NOT EXISTS unlimited_hour_seen_window_idx
    ON unlimited_hour_seen(panel_id, window_at);

CREATE TABLE IF NOT EXISTS unlimited_user_hourly (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id          INTEGER NOT NULL,
    client_id         INTEGER NOT NULL,
    window_at         INTEGER NOT NULL,
    username          TEXT    NOT NULL DEFAULT '',
    status            TEXT    NOT NULL DEFAULT '',
    expire_at         INTEGER NOT NULL DEFAULT 0,
    data_limit        INTEGER NOT NULL DEFAULT 0,
    used_traffic      INTEGER NOT NULL DEFAULT 0,
    devices           INTEGER NOT NULL DEFAULT 0,
    last_status_change INTEGER NOT NULL DEFAULT 0,
    seen              INTEGER NOT NULL DEFAULT 0,
    charged           INTEGER NOT NULL DEFAULT 0,
    amount            INTEGER NOT NULL DEFAULT 0,
    first_seen_at     INTEGER NOT NULL DEFAULT 0,
    last_seen_at      INTEGER NOT NULL DEFAULT 0,
    created_at        INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_user_hourly_uq
    ON unlimited_user_hourly(panel_id, client_id, window_at);
CREATE INDEX IF NOT EXISTS unlimited_user_hourly_window_idx
    ON unlimited_user_hourly(panel_id, window_at);
CREATE INDEX IF NOT EXISTS unlimited_user_hourly_charge_idx
    ON unlimited_user_hourly(panel_id, charged, window_at);

CREATE TABLE IF NOT EXISTS unlimited_hour_settlements (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id      INTEGER NOT NULL,
    window_at     INTEGER NOT NULL,
    active_users  INTEGER NOT NULL DEFAULT 0,
    hourly_price  INTEGER NOT NULL DEFAULT 0,
    rent_amount   INTEGER NOT NULL DEFAULT 0,
    amount        INTEGER NOT NULL DEFAULT 0,
    status        TEXT    NOT NULL DEFAULT 'pending',
    prepaid_amount INTEGER NOT NULL DEFAULT 0,
    wallet_amount  INTEGER NOT NULL DEFAULT 0,
    created_at    INTEGER NOT NULL DEFAULT 0,
    settled_at    INTEGER NOT NULL DEFAULT 0,
    reported_at   INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS unlimited_hour_settlement_uq
    ON unlimited_hour_settlements(panel_id, window_at);
CREATE INDEX IF NOT EXISTS unlimited_hour_settlement_status_idx
    ON unlimited_hour_settlements(status, window_at);

CREATE TABLE IF NOT EXISTS discounts (
    code       TEXT PRIMARY KEY,
    percent    INTEGER NOT NULL DEFAULT 0,
    amount     INTEGER NOT NULL DEFAULT 0,
    max_uses   INTEGER NOT NULL DEFAULT 0,
    uses       INTEGER NOT NULL DEFAULT 0,
    expires_at INTEGER,
    active     INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS discount_uses (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    code       TEXT    NOT NULL,
    tg_id      INTEGER NOT NULL,
    order_id   INTEGER,
    panel_id   INTEGER,
    percent    INTEGER NOT NULL DEFAULT 0,
    days       INTEGER NOT NULL DEFAULT 30,
    created_at INTEGER NOT NULL,
    expires_at INTEGER
);

CREATE TABLE IF NOT EXISTS settings (
    key   TEXT PRIMARY KEY,
    value TEXT
);

/* Reset markers are deliberately separate from the historical orders ledger:
   an administrator can grant a user a fresh trial quota without rewriting an
   already delivered (and possibly paid) trial order. */
CREATE TABLE IF NOT EXISTS trial_quota_resets (
    tg_id       INTEGER PRIMARY KEY,
    order_floor INTEGER NOT NULL DEFAULT 0,
    reset_at    INTEGER NOT NULL,
    reset_by    INTEGER NOT NULL DEFAULT 0
);

/* سفارشِ باز هنگام ریست نباید با تغییر وضعیت بعدی سهمیه را دور بزند. این
   carry-over فقط شناسهٔ claimهای باز را نگه می‌دارد؛ خودِ سفارش/سابقه هرگز
   بازنویسی نمی‌شود. */
CREATE TABLE IF NOT EXISTS trial_quota_carryovers (
    tg_id       INTEGER NOT NULL,
    order_id    INTEGER NOT NULL,
    reset_at    INTEGER NOT NULL,
    PRIMARY KEY (tg_id, order_id)
);
CREATE INDEX IF NOT EXISTS trial_quota_carryovers_order_idx
    ON trial_quota_carryovers(order_id);

/* نقش‌های چندسطحی ادمین؛ مالک اصلی عمداً این‌جا ذخیره نمی‌شود و از .env قفل است. */
CREATE TABLE IF NOT EXISTS admin_roles (
    tg_id       INTEGER PRIMARY KEY,
    role        TEXT NOT NULL,
    created_at  INTEGER NOT NULL DEFAULT 0,
    created_by  INTEGER NOT NULL DEFAULT 0,
    CHECK(role IN ('finance','support','manager','coowner'))
);

CREATE TABLE IF NOT EXISTS tg_state (
    uid        INTEGER PRIMARY KEY,
    state      TEXT,
    data       TEXT,
    updated_at INTEGER NOT NULL
);

/* محدودسازی موقتِ «همان یک کاربر» (نه کل پنل):
   username، panel_id، restricted_at و unban_at */
CREATE TABLE IF NOT EXISTS temp_restricted_users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    panel_id      INTEGER NOT NULL DEFAULT 0,
    tg_id         INTEGER NOT NULL DEFAULT 0,
    username      TEXT    NOT NULL DEFAULT '',
    restricted_at INTEGER NOT NULL DEFAULT 0,
    unban_at      INTEGER NOT NULL DEFAULT 0,
    devices       INTEGER NOT NULL DEFAULT 0,
    max_allowed   INTEGER NOT NULL DEFAULT 0,
    reason        TEXT    NOT NULL DEFAULT 'device_limit'
);
CREATE UNIQUE INDEX IF NOT EXISTS temp_restricted_users_uq
    ON temp_restricted_users(panel_id, username);

CREATE TABLE IF NOT EXISTS kyc_cards (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id       INTEGER NOT NULL,
    card_number TEXT NOT NULL,
    bank        TEXT NOT NULL DEFAULT '',
    status      TEXT NOT NULL DEFAULT 'pending',
    level       INTEGER NOT NULL DEFAULT 0,
    created_at  INTEGER NOT NULL,
    verified_at INTEGER,
    verified_by INTEGER,
    photo_id    TEXT
);

CREATE INDEX IF NOT EXISTS idx_kyc_cards_user ON kyc_cards(tg_id);

CREATE TABLE IF NOT EXISTS kyc_requests (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id       INTEGER NOT NULL,
    level       INTEGER NOT NULL,
    status      TEXT NOT NULL DEFAULT 'pending',
    payload     TEXT,
    photo_id    TEXT,
    card_id     INTEGER,
    reason      TEXT,
    created_at  INTEGER NOT NULL,
    reviewed_at INTEGER,
    reviewed_by INTEGER,
    admin_msg   TEXT
);

CREATE INDEX IF NOT EXISTS idx_kyc_req_user ON kyc_requests(tg_id);

CREATE TABLE IF NOT EXISTS nav_stack (
    uid        INTEGER PRIMARY KEY,
    data       TEXT,
    updated_at INTEGER NOT NULL
);

/* دکمه‌های پاسخ پشتیبانی به گیرندهٔ اصلی bind می‌شوند؛ شناسهٔ ticket به‌تنهایی
   هرگز برای بازکردن گفتگو کافی نیست. */
CREATE TABLE IF NOT EXISTS support_reply_tickets (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    tg_id       INTEGER NOT NULL,
    admin_id    INTEGER NOT NULL,
    created_at  INTEGER NOT NULL,
    expires_at  INTEGER NOT NULL,
    consumed_at INTEGER
);
CREATE INDEX IF NOT EXISTS support_reply_tickets_user_idx
    ON support_reply_tickets(tg_id, expires_at);
SQL;

function db_bootstrap(): void
{
    DB::pdo()->exec(PANEL_SCHEMA);
    // ستون‌های تازه برای دیتابیس‌های قدیمی‌تر
    $wanted = [
        'products'  => ['panel_id' => 'INTEGER', 'category_id' => 'INTEGER',
                        'extra_block_size' => 'INTEGER DEFAULT 1000',
                        'extra_block_price' => 'INTEGER DEFAULT 0',
                        'sale_type' => "TEXT NOT NULL DEFAULT 'metered'",
                        'per_user_price' => 'INTEGER NOT NULL DEFAULT 0',
                        'min_users' => 'INTEGER NOT NULL DEFAULT 1',
                        'prepaid_amount' => 'INTEGER NOT NULL DEFAULT 0',
                        'speed_limit_mbps' => 'INTEGER NOT NULL DEFAULT 0',
                        'unlimited_billing_mode' => "TEXT NOT NULL DEFAULT 'legacy'"],
        'rb_roles' => ['limits' => "TEXT NOT NULL DEFAULT '{}'"],
        'pg_panels' => ['category_id' => 'INTEGER', 'api_key' => 'TEXT',
                        'dashboard_path' => "TEXT NOT NULL DEFAULT '/dashboard/'",
                        /* نوع پنل: pasarguard (کلید API) یا rebecca (یوزرنیم/رمز) */
                        'kind' => "TEXT NOT NULL DEFAULT 'pasarguard'",
                        'username' => "TEXT NOT NULL DEFAULT ''",
                        'password' => "TEXT NOT NULL DEFAULT ''"],
        'discounts' => ['per_user' => 'INTEGER DEFAULT 1', 'first_only' => 'INTEGER DEFAULT 0',
                        'days' => 'INTEGER DEFAULT 30', 'hours' => 'INTEGER DEFAULT 0',
                        'created_at' => 'INTEGER DEFAULT 0',
                        'max_users' => 'INTEGER DEFAULT 0'],
        'unlimited_hour_settlements' => ['prepaid_amount' => 'INTEGER NOT NULL DEFAULT 0',
                        'wallet_amount' => 'INTEGER NOT NULL DEFAULT 0',
                        'rent_amount' => 'INTEGER NOT NULL DEFAULT 0'],
        'receipts'  => ['card_chat' => 'TEXT', 'card_msg' => 'INTEGER DEFAULT 0'],
        'users'     => ['kyc_level' => 'INTEGER DEFAULT 0', 'kyc_phone' => 'TEXT',
                        'phone' => 'TEXT',
                        'discount_percent' => 'INTEGER DEFAULT 0',
                        'discount_until' => 'INTEGER',
                        'deposit_count' => 'INTEGER DEFAULT 0',
                        'ref_cash_paid' => 'INTEGER DEFAULT 0',
                        'ref_reward_total' => 'INTEGER DEFAULT 0'],
        'panels'    => ['pg_panel_id' => 'INTEGER', 'user_cap' => 'INTEGER DEFAULT 0',
                        'billing_start_at' => 'INTEGER DEFAULT 0',
                        'prepaid_amount' => 'INTEGER DEFAULT 0',
                        'prepaid_left' => 'INTEGER NOT NULL DEFAULT 0',
                        'is_trial' => 'INTEGER DEFAULT 0',
                        'is_unlimited' => 'INTEGER DEFAULT 0',
                        'unlimited_user_price' => 'INTEGER NOT NULL DEFAULT 0',
                        'unlimited_min_users' => 'INTEGER NOT NULL DEFAULT 1',
                        'unlimited_billing_mode' => "TEXT NOT NULL DEFAULT 'legacy'",
                        'hourly_paused' => 'INTEGER DEFAULT 0',
                        'violation_until' => 'INTEGER', 'violation_count' => 'INTEGER DEFAULT 0',
                        'last_devices' => 'INTEGER DEFAULT 0',
                        'billed_bytes' => 'INTEGER DEFAULT 0',
                        'last_devices_max' => 'INTEGER DEFAULT 0',
                        'last_hwid_limit' => 'INTEGER DEFAULT 0',
                        'last_users' => 'INTEGER DEFAULT 0',
                        'last_synced_at' => 'INTEGER DEFAULT 0',
                        'suspended_reason' => 'TEXT',
                        'discount_percent' => 'INTEGER DEFAULT 0',
                        'discount_until' => 'INTEGER'],
    ];
    foreach ($wanted as $table => $columns) {
        $have = [];
        foreach (DB::all("PRAGMA table_info($table)") as $row) {
            $have[] = $row['name'];
        }
        foreach ($columns as $column => $type) {
            if (!in_array($column, $have, true)) {
                DB::pdo()->exec("ALTER TABLE $table ADD COLUMN $column $type");
                log_line('info', "migration: added $table.$column");
                if ($table === 'panels' && $column === 'billed_bytes') {
                    /* پنل‌هایی که از قبل مصرف دارند: گذشته یک‌بار به‌عنوان
                       «حساب‌شده» علامت می‌خورد تا دوباره کسر نشود */
                    DB::pdo()->exec('UPDATE panels SET billed_bytes = '
                        . '(CAST(last_usage / 1073741824 AS INTEGER) * 1073741824)');
                }
            }
        }
    }
    /* Compatibility snapshot migration for the hourly-unlimited model.
       Existing catalog entries and all sold panels remain legacy, independently
       of any later product edit.  Only explicitly created/converted products
       can enter the new hourly route. */
    try {
        $hourlyMigration = (string) DB::val("SELECT value FROM settings WHERE key='migration_unlimited_hourly_v1'", [], '');
        if ($hourlyMigration !== 'done') {
            DB::exec("UPDATE products SET unlimited_billing_mode='legacy' "
                . "WHERE COALESCE(unlimited_billing_mode, '') NOT IN ('legacy','hourly')");
            DB::exec("UPDATE panels SET unlimited_billing_mode='legacy' "
                . "WHERE COALESCE(unlimited_billing_mode, '') NOT IN ('legacy','hourly')");
            DB::exec("INSERT INTO settings(key,value) VALUES('migration_unlimited_hourly_v1','done') "
                . "ON CONFLICT(key) DO UPDATE SET value='done'");
            log_line('info', 'migration: hourly-unlimited compatibility snapshots preserved');
        }
    } catch (Throwable $ex) {
        log_line('warning', 'migration hourly-unlimited failed: ' . $ex->getMessage());
    }

    /* v3.18.7: old capacity-clock rows are kept for audit but are never allowed
       to charge an upgraded unlimited panel. The new meter starts with a clean,
       per-client live-time ledger; no offline/capacity backlog is synthesized. */
    try {
        $onlineMigration = (string) DB::val("SELECT value FROM settings WHERE key='migration_unlimited_online_v3187'", [], '');
        if ($onlineMigration !== 'done') {
            DB::exec("UPDATE unlimited_billing_units SET active=0 WHERE active=1 AND panel_id IN "
                . "(SELECT id FROM panels WHERE is_unlimited=1 AND unlimited_billing_mode='hourly')");
            /* A v3.18.6 capacity-debt hold has no live-minute debt after this
               migration. Let the new worker re-check it and resume safely. */
            DB::exec("UPDATE panels SET suspended_reason='online_balance' WHERE is_unlimited=1 "
                . "AND unlimited_billing_mode='hourly' AND status='suspended' "
                . "AND suspended_reason='hourly_balance'");
            DB::exec("INSERT INTO settings(key,value) VALUES('migration_unlimited_online_v3187','done') "
                . "ON CONFLICT(key) DO UPDATE SET value='done'");
            log_line('info', 'migration: unlimited capacity clocks retired for live-minute billing');
        }
    } catch (Throwable $ex) {
        log_line('warning', 'migration unlimited online billing failed: ' . $ex->getMessage());
    }

    /* مهاجرت: جدول قدیمی device_cuts (قطع کل کانفیگ) → temp_restricted_users
       (محدودسازی فقط همان کاربر). ردیف‌های زنده حفظ می‌شوند. */
    try {
        $legacy = DB::all("SELECT name FROM sqlite_master WHERE type='table' AND name='device_cuts'");
        if ($legacy !== []) {
            foreach (DB::all('SELECT * FROM device_cuts') as $row) {
                $username = (string) ($row['username'] ?? '');
                if ($username === '') {
                    continue;
                }
                $unban = (int) ($row['until'] ?? 0) ?: (int) ($row['created_at'] ?? now_ts()) + 600;
                DB::exec('INSERT OR IGNORE INTO temp_restricted_users'
                    . '(panel_id, tg_id, username, restricted_at, unban_at, devices, max_allowed, reason)'
                    . ' VALUES(?,?,?,?,?,?,?,?)',
                    [(int) ($row['panel_id'] ?? 0), (int) ($row['tg_id'] ?? 0), $username,
                     (int) ($row['created_at'] ?? now_ts()), $unban,
                     (int) ($row['devices'] ?? 0), (int) ($row['max_allowed'] ?? 0), 'device_limit']);
            }
            DB::pdo()->exec('DROP TABLE device_cuts');
            log_line('info', 'migration: device_cuts → temp_restricted_users');
        }
    } catch (Throwable $ex) {
        log_line('warning', 'migration device_cuts failed: ' . $ex->getMessage());
    }

    /* حساب خودِ ربات هیچ‌وقت کاربر یا کیف پول نیست — ردیف‌های سرگردان پاک می‌شوند */
    $selfId = bot_self_id();
    if ($selfId > 0) {
        foreach (['users', 'wallet_tx', 'slots'] as $table) {
            try {
                DB::exec("DELETE FROM $table WHERE tg_id=?", [$selfId]);
            } catch (Throwable $ex) {
                // جدول هنوز ساخته نشده — مشکلی نیست
            }
        }
    }
    /* نقش‌های قدیمی PANEL_ADMINS یک‌بار به سطح محدود پشتیبانی منتقل می‌شوند.
       مالک اصلی همچنان فقط از .env تعیین می‌شود. */
    wallet_lifecycle_bootstrap();
    if (function_exists('admin_roles_bootstrap')) {
        admin_roles_bootstrap();
    }
}

