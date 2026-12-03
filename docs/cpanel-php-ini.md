# قيم PHP المطلوبة على cPanel (رفع الملفات)

عيّنها من **MultiPHP INI Editor** (أو `.user.ini` في **جذر الويب `public_html/`**):

> نقطة دخول Laravel على cPanel هي `public_html/index.php`، فـ PHP يقرأ `.user.ini` من `public_html/` وليس من `~/rpm/public/`.
> سكربت النشر (`scripts/deploy-cpanel-ssh.sh` ← `scripts/cpanel-install-user-ini.sh`) يضيف بلوك `RPM uploads` في آخر `public_html/.user.ini` دون المساس ببقية الملف، ويحفظ النسخة الأصلية خارج الويب في `~/.rpm-user-ini.original`.
> PHP يخزّن `.user.ini` مؤقتاً (`user_ini.cache_ttl` ≈ ٥ دقائق) فقد يتأخر ظهور القيم الجديدة بعد النشر.
> إن ظهرت رسالة «حد السيرفر الحالي (2 ميجا)» رغم ذلك فالمضيف يفرض القيم من إعدادات PHP نفسها: عدّلها من MultiPHP INI Editor (الوضع الأساسي) لنفس الدومين.

| المفتاح | القيمة المطلوبة |
|---------|-----------------|
| `upload_max_filesize` | `400M` |
| `post_max_size` | `450M` |
| `max_file_uploads` | `20` |
| `max_execution_time` | `600` |
| `memory_limit` | `512M` |
| `file_uploads` | `On` |

ملاحظات:
- `post_max_size` أكبر من أكبر ملف (400 ميجا) بهامش multipart.
- حدود التطبيق في `config/uploads.php`: صورة **400 ميجا** · فيديو **400 ميجا** · PDF 40 ميجا.
- صور العربية حتى ١٢ · صور/فيديو المخالفة حتى ١٢ (`photo_paths`) مع اختيار متعدد من المعرض.
- إن بقي PHP على 2M ستظهر رسالة عربية توضّح حد السيرفر، والرفع سيفشل حتى تُرفع الحدود على الاستضافة (`upload_max_filesize=400M` · `post_max_size=450M`).
- لا Livewire/Filament في هذا المشروع؛ الرفع عبر `POST /api/media` فقط.
