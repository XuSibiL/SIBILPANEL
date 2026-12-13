#!/usr/bin/env bash
# SIBIL PANEL — nightly backup (DB + .env + code) — 14 روز نگهداری
set -uo pipefail
APP="${APP:-/opt/sibil}"
DEST="${DEST:-/root/sibil-backups}"
KEEP="${KEEP:-14}"
LOG="${LOG:-/var/log/sibil-backup.log}"
mkdir -p "$DEST"
ts="$(date +%Y%m%d-%H%M)"
log() { echo "$(date '+%F %T') $*" >> "$LOG"; }

# ۱) دیتابیس — با SQLite3::backup تا WAL هم تمیز بیاید
db="$APP/sibil.sqlite3"
ok_db=0
if [[ -f "$db" ]]; then
  tmpdb="/tmp/sibil-db-$ts.sqlite3"
  rm -f "$tmpdb"
  if su -s /bin/bash sibil -c "php -r '\$s=new SQLite3(\"$db\", SQLITE3_OPEN_READONLY); \$d=new SQLite3(\"$tmpdb\"); \$s->backup(\$d); \$d->close(); \$s->close();'" 2>>"$LOG" \
     && [[ -s "$tmpdb" ]]; then
    gzip -c "$tmpdb" > "$DEST/sibil-db-$ts.sqlite3.gz" && ok_db=1
  fi
  rm -f "$tmpdb"
  if [[ $ok_db -eq 0 ]]; then
    # فالبک: کپی خام سه فایل
    tar -czf "$DEST/sibil-db-$ts.raw.tar.gz" -C "$APP" sibil.sqlite3 sibil.sqlite3-wal sibil.sqlite3-shm 2>/dev/null && ok_db=1
  fi
fi

# ۲) کد — همان چیزی که روی سرور اجرا می‌شود
if tar -czf "$DEST/sibil-code-$ts.tar.gz" -C "$APP" \
     sibil.php VERSION deploy.sh src build README.md 2>/dev/null; then ok_code=1; else ok_code=0; fi

# ۳) تنظیمات/رازها (فقط مالک ریشه)
if tar -czf "$DEST/sibil-env-$ts.tar.gz" -C "$APP" .env 2>/dev/null; then chmod 600 "$DEST/sibil-env-$ts.tar.gz"; fi

# ۴) نگهداری: فقط آخرین KEEP نسخه از هر نوع
for p in sibil-db sibil-code sibil-env; do
  ls -1t "$DEST/$p"-* 2>/dev/null | tail -n +$((KEEP+1)) | xargs -r rm -f
done

log "backup ts=$ts db=$ok_db code=$ok_code dest=$DEST"
echo "$(date '+%F %T') backup → $DEST (db=$ok_db code=$ok_code)"
exit 0
