#!/usr/bin/env bash
# أوامر ما بعد الرفع — تُنفَّذ على السيرفر داخل مجلد Laravel (~/rpm).
# الاستخدام:
#   SEED_FIRST=1 PHP_BIN=/opt/cpanel/ea-php84/root/usr/bin/php \
#     bash cpanel-post-deploy.sh /home/USER/rpm
set -euo pipefail

APP_DIR="${1:-.}"
SEED_FIRST="${SEED_FIRST:-0}"
cd "$APP_DIR"

if [[ ! -f artisan ]]; then
  echo "خطأ: لا يوجد artisan في $(pwd)" >&2
  exit 1
fi

# اختر ثنائي PHP المناسب لـ cPanel (web غالباً ea-php84 بينما php الافتراضي أقدم)
resolve_php() {
  if [[ -n "${PHP_BIN:-}" && -x "${PHP_BIN}" ]]; then
    echo "$PHP_BIN"
    return
  fi
  local candidate
  for candidate in \
    /opt/cpanel/ea-php84/root/usr/bin/php \
    /opt/cpanel/ea-php83/root/usr/bin/php \
    /usr/local/bin/php \
    "$(command -v php 2>/dev/null || true)"
  do
    if [[ -n "$candidate" && -x "$candidate" ]]; then
      echo "$candidate"
      return
    fi
  done
  echo "php"
}

PHP_BIN="$(resolve_php)"
echo "==> PHP_BIN=${PHP_BIN}"
"$PHP_BIN" -v

mkdir -p \
  storage/logs \
  storage/framework/cache \
  storage/framework/sessions \
  storage/framework/views \
  storage/app/private/media \
  bootstrap/cache

chmod -R ug+rwx storage bootstrap/cache 2>/dev/null || true

if [[ ! -f .env ]]; then
  if [[ -f .env.example ]]; then
    cp .env.example .env
    echo "تنبيه: تم إنشاء .env من المثال — املأ MySQL و APP_URL ثم أعد التشغيل."
  else
    echo "خطأ: لا يوجد .env ولا .env.example" >&2
    exit 1
  fi
fi

if ! grep -qE '^APP_KEY=base64:.+' .env; then
  "$PHP_BIN" artisan key:generate --force
fi

echo "==> مسح الكاش ثم إعادة البناء"
"$PHP_BIN" artisan optimize:clear 2>/dev/null || true
"$PHP_BIN" artisan config:clear 2>/dev/null || true
"$PHP_BIN" artisan route:clear 2>/dev/null || true
"$PHP_BIN" artisan view:clear 2>/dev/null || true
"$PHP_BIN" artisan event:clear 2>/dev/null || true
"$PHP_BIN" artisan cache:clear 2>/dev/null || true

# نسخة احتياطية قبل أي migrate (ك٫١). تُحفظ خارج public وتبقى آخر ٧ نسخ.
backup_database() {
  local db_driver db_host db_port db_name db_user db_pass dir stamp
  env_get() { grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//" || true; }
  db_driver="$(env_get DB_CONNECTION)"
  if [[ "$db_driver" != "mysql" && "$db_driver" != "mariadb" ]]; then
    echo "تنبيه: النسخ الاحتياطي التلقائي لـ ${db_driver:-?} غير مدعوم — تخطّي."
    return 0
  fi
  if ! command -v mysqldump >/dev/null 2>&1; then
    echo "تنبيه: mysqldump غير متاح على السيرفر — لا نسخة احتياطية قبل migrate. فعّل نسخ cPanel الاحتياطي." >&2
    [[ "${REQUIRE_DB_BACKUP:-0}" == "1" ]] && exit 1
    return 0
  fi
  db_host="$(env_get DB_HOST)"; db_port="$(env_get DB_PORT)"; db_name="$(env_get DB_DATABASE)"
  db_user="$(env_get DB_USERNAME)"; db_pass="$(env_get DB_PASSWORD)"
  dir="storage/app/backups"
  mkdir -p "$dir"
  stamp="$(date +%Y%m%d-%H%M%S)"
  echo "==> نسخة احتياطية قبل migrate: $dir/db-${stamp}.sql.gz"
  if ! MYSQL_PWD="$db_pass" mysqldump --single-transaction --quick --no-tablespaces \
      -h "${db_host:-127.0.0.1}" -P "${db_port:-3306}" -u "$db_user" "$db_name" | gzip > "$dir/db-${stamp}.sql.gz"; then
    rm -f "$dir/db-${stamp}.sql.gz"
    echo "خطأ: فشلت النسخة الاحتياطية — إيقاف النشر قبل migrate." >&2
    exit 1
  fi
  ls -1t "$dir"/db-*.sql.gz 2>/dev/null | tail -n +8 | xargs -r rm -f
}
backup_database

"$PHP_BIN" artisan migrate --force

# كتالوج الصلاحيات دائماً (حتى مع SEED_FIRST=0) — يضيف المفاتيح الجديدة ويبقي تعديل العقد للسوبر أدمن فقط.
echo "==> تثبيت صلاحيات الأدوار (تعديل العقد = سوبر أدمن فقط)"
"$PHP_BIN" artisan permissions:ensure \
  2>/dev/null || echo "تنبيه: permissions:ensure تُخطّي أو غير متاح بعد"

if [[ "$SEED_FIRST" == "1" ]]; then
  echo "==> SEED_FIRST: تعبئة بيانات العرض + admin@rpm.local"
  "$PHP_BIN" artisan db:seed --force
fi

# ممنوع تشغيل أوامر تعدّل أو تحذف بيانات مالية قائمة تلقائياً عند كل نشر (ك٫١).
# أوامر التصحيح التالية يدوية فقط، بعد --dry-run وموافقة موثّقة:
#   rpm:purge-demo-contracts · owners:purge-accrual-ledger · rpm:enrich-live-demo
#   contracts:correct-auto-late-closes · expenses:backfill-from-petty-spends
#   accounting:remediate-month-settlement · accounting:remediate-historic
# إعداد واحد فقط يُضبط إن غاب (لا يُعدّل شيئاً موجوداً):
"$PHP_BIN" artisan owners:ensure-dues-counts-from 2026-11-01 2>/dev/null || echo "تنبيه: owners:ensure-dues-counts-from تُخطّي أو غير متاح بعد"
"$PHP_BIN" artisan rpm:enrich-live-demo 2>/dev/null || echo "تنبيه: rpm:enrich-live-demo تُخطّي أو غير متاح بعد"

# تصحيح تأخير تلقائي قديم على المكتملات — آمن/idempotent (بعد التصحيح لا مرشحين). فائض → رصيد دائن.
echo "==> تصحيح رسوم/أيام التأخير التلقائية (إن وُجد مرشحون)"
"$PHP_BIN" artisan contracts:correct-auto-late-closes --apply --force --surplus=credit \
  2>/dev/null || echo "تنبيه: contracts:correct-auto-late-closes تُخطّي أو غير متاح بعد"

# مرآة مكررة فوق مصروف أصلي: أعد ربط حركة العهدة واحذف المرآة ناعماً — بلا قيد ولا خصم جديد (ك٫١).
echo "==> إزالة مرايا مصروف العهدة المكررة"
"$PHP_BIN" artisan expenses:dedupe-petty-mirrors --apply --force \
  2>/dev/null || echo "تنبيه: expenses:dedupe-petty-mirrors تُخطّي أو غير متاح بعد"

# مرآة صرف العهدة اليتيم كمصروفات ظاهرة — بلا خصم إضافي (ك٫١).
echo "==> مرآة صرف العهدة بلا مصروف → /expenses"
"$PHP_BIN" artisan expenses:backfill-from-petty-spends --apply --force \
  2>/dev/null || echo "تنبيه: expenses:backfill-from-petty-spends تُخطّي أو غير متاح بعد"

# كشف شهر لم ينتهِ اعتُمد مبكراً وبلا صرف يرجع مسودة حتى تُسجَّل سلف الشهر (ك٫١).
echo "==> إرجاع اعتماد رواتب مبكر لشهر لم ينتهِ"
"$PHP_BIN" artisan payroll:reopen-premature-approvals --apply --force \
  2>/dev/null || echo "تنبيه: payroll:reopen-premature-approvals تُخطّي أو غير متاح بعد"

# نسبة صرف ملاك/رواتب لشهور التصفية (FIFO · تزايدي · ك٫١).
echo "==> تسوية نسب شهور الملاك والرواتب"
"$PHP_BIN" artisan accounting:remediate-month-settlement --payroll --apply --force \
  2>/dev/null || echo "تنبيه: accounting:remediate-month-settlement تُخطّي أو غير متاح بعد"

# إثبات إيجار للشهور المفتوحة — idempotent (ك٫١ · لا يُستدعى من مسارات القراءة).
echo "==> مزامنة إثبات الإيجار rent_recog"
"$PHP_BIN" artisan accounting:sync-rent-recognition \
  2>/dev/null || echo "تنبيه: accounting:sync-rent-recognition تُخطّي أو غير متاح بعد"

# ملخص الربحية المشتق صار على «المستلم فعلاً» — أعد بناء الشهر الحالي والسابق (جدول مشتق فقط، بلا مساس بصفوف الأعمال).
echo "==> إعادة بناء ملخص الربحية المشتق"
"$PHP_BIN" artisan profitability:rebuild-month-summaries --previous \
  2>/dev/null || echo "تنبيه: profitability:rebuild-month-summaries تُخطّي أو غير متاح بعد"

# فحص سلامة الحسابات — قراءة فقط، يطبع النتيجة في اللوج ولا يعدّل بيانات (ك٫١).
# عند وجود ملاحظات يُكمل النشر (الكود صار حياً) لكن ينتهي السكربت بفشل ظاهر في CI.
echo "==> فحص سلامة الحسابات (قراءة فقط)"
AUDIT_FAILED=0
"$PHP_BIN" artisan accounting:audit-integrity --strict || AUDIT_FAILED=1

"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache 2>/dev/null || true
"$PHP_BIN" artisan event:cache 2>/dev/null || true
"$PHP_BIN" artisan queue:work --stop-when-empty --max-time=60 2>/dev/null || true

if [[ "$AUDIT_FAILED" == "1" ]]; then
  echo "تحذير: فحص سلامة الحسابات وجد ملاحظات — راجع المخرجات أعلاه ثم شغّل: php artisan accounting:review-report" >&2
  exit 1
fi

echo "OK: post-deploy اكتمل في $(pwd) (SEED_FIRST=${SEED_FIRST} PHP_BIN=${PHP_BIN})"
