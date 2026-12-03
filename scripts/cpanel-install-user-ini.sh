#!/usr/bin/env bash
# يثبّت حدود الرفع (من backend/public/.user.ini) داخل .user.ini في جذر الويب على cPanel.
#
# لا يستبدل الملف: يحذف بلوك RPM القديم فقط (إن وُجد) ثم يضيف النسخة الحالية في آخر الملف،
# فتبقى إعدادات المضيف/MultiPHP INI Editor كما هي، وآخر تعريف يغلب (PHP يقرأ .user.ini بالترتيب).
# آمن للتكرار (idempotent) ويحفظ النسخة الأصلية الأولى خارج جذر الويب (~/.rpm-user-ini.original).
#
# الاستخدام: bash cpanel-install-user-ini.sh <target .user.ini> <source block file>
set -euo pipefail

TARGET="${1:?المسار الهدف .user.ini}"
SOURCE="${2:?ملف الإعدادات المصدر}"
BEGIN='; >>> RPM uploads (managed by deploy — لا تعدّل بين العلامتين)'
END='; <<< RPM uploads'

[[ -f "$SOURCE" ]] || { echo "خطأ: لا يوجد $SOURCE" >&2; exit 1; }

touch "$TARGET"

TMP="$(mktemp)"
trap 'rm -f "$TMP" "${TMP}.new"' EXIT

awk -v b="$BEGIN" -v e="$END" '
  $0 == b { skip = 1; next }
  $0 == e { skip = 0; next }
  !skip { print }
' "$TARGET" > "$TMP"

# أزل الأسطر الفارغة في نهاية الملف حتى لا تتراكم مع كل نشر
while [[ -s "$TMP" && -z "$(tail -n 1 "$TMP")" ]]; do
  sed -i '$ d' "$TMP"
done

{
  [[ -s "$TMP" ]] && cat "$TMP" && echo
  echo "$BEGIN"
  grep -v '^[[:space:]]*$' "$SOURCE"
  echo "$END"
} > "${TMP}.new"

if cmp -s "${TMP}.new" "$TARGET"; then
  rm -f "${TMP}.new"
  echo "OK: $TARGET محدّث مسبقاً — لا تغيير"
  exit 0
fi

BACKUP="${RPM_USER_INI_BACKUP:-$HOME/.rpm-user-ini.original}"
if [[ -s "$TARGET" && ! -e "$BACKUP" ]]; then
  cp -p "$TARGET" "$BACKUP"
fi
cat "${TMP}.new" > "$TARGET"
echo "OK: تم تثبيت حدود الرفع في $TARGET (النسخة الأصلية خارج الويب: $BACKUP)"
