# قيم PHP المطلوبة على cPanel (رفع الملفات)

عيّنها من **MultiPHP INI Editor** (أو `.user.ini` في `public/`):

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
