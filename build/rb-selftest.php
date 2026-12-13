<?php
declare(strict_types=1);
/* تست زندهٔ RbPanel روی سرور — از داده‌های واقعی پنل ربکا استفاده می‌کند،
   هیچ ردیفی در pg_panels اضافه نمی‌کند و ادمین آزمایشی را در پایان پاک می‌کند. */
require '/opt/sibil/sibil.php';

$row = [
    'id' => 0,
    'name' => 'RBTEST',
    'url' => getenv('RB_URL') ?: 'http://127.0.0.1:19000',
    'kind' => 'rebecca',
    'username' => 'admin',
    'password' => 'BBLf5rNxSFgOEB',
    'dashboard_path' => '/dashboard/',
    'api_key' => '',
];

$c = panel_client($row);
echo 'class: ', get_class($c), "\n";
echo 'panel_kind: ', panel_kind($row), "\n";
$me = $c->me();
echo 'me: ', json_encode($me, JSON_UNESCAPED_UNICODE) === false ? '' : json_encode($me, JSON_UNESCAPED_UNICODE), "\n";
$own = $c->own_admin_info();
echo 'own_admin: username=', (string) ($own['username'] ?? '?'), ' users=', (string) ($own['total_users'] ?? '?'), "\n";
$svc = $c->services();
echo 'services: ', count($svc), ' → ', implode(', ', array_map(static fn ($s) => (int) $s['id'] . ':' . (string) $s['name'], array_slice($svc, 0, 4))), "\n";
$grp = $c->groups();
echo 'groups: ', count($grp), "\n";
$gid = $c->group_ensure('SIBIL-RB-SELFTEST');
echo 'group_ensure: ', $gid, "\n";
echo 'services cache: ', count(rb_panel_services($row)), "\n";

/* نقش آزمایشی در DB (بعداً پاک می‌شود) */
$roleId = DB::exec('INSERT INTO rb_roles(panel_id,name,role,permissions,services,users_limit,'
    . 'speed_limit,ip_limit,note,active,created_at) VALUES(?,?,?,?,?,?,?,?,?,1,?)',
    [0, 'SELFTEST-ROLE', 'standard',
     json_encode(['users.create', 'users.delete', 'users.reset_usage', 'users.manage_speed_limit',
         'users.manage_ip_limit']), json_encode(array_map(static fn ($s) => (int) $s['id'], array_slice($svc, 0, 1))),
     0, 20, 2, 'selftest', now_ts()]);
echo 'role_id: ', $roleId, "\n";
echo 'permissions payload: ', json_encode(rb_permissions_build(rb_role_permission_keys(rb_role_get($roleId)))), "\n";

$uname = 'rbtest' . substr((string) time(), -5);
try {
    $created = $c->create_admin($uname, 'Sibil!Pass123', $roleId, [
        'users_limit' => 3, 'ip_limit' => 2, 'speed_limit' => 20, 'group_id' => $gid,
        'note' => 'selftest',
    ]);
    echo 'create_admin ok: ', (string) ($created['username'] ?? $uname), "\n";
    $info = $c->admin_info($uname);
    echo 'admin_info: role=', (string) ($info['role'] ?? '?'),
        ' users_limit=', (string) ($info['users_limit'] ?? '?'),
        ' data_limit=', (string) ($info['data_limit'] ?? '0'), "\n";
    echo 'usage: ', json_encode($c->usage((int) ($info['id'] ?? 0), $uname)), "\n";
    echo 'users_of: ', count($c->users_of($uname)), "\n";
    echo 'users_of_all: ', count($c->users_of_all($uname)), "\n";
    $c->set_admin_users_limit($uname, 5);
    echo 'set_admin_users_limit ok', "\n";
    $c->set_password($uname, 'Sibil!Pass456');
    echo 'set_password ok', "\n";
    $c->delete_admin_by_username($uname);
    echo 'delete_admin ok', "\n";
} catch (Throwable $ex) {
    echo 'ERR: ', get_class($ex), ' — ', $ex->getMessage(), "\n";
    try { $c->delete_admin_by_username($uname); } catch (Throwable $e2) {}
}
DB::exec('DELETE FROM rb_roles WHERE id=?', [$roleId]);
echo "cleanup done\n";
