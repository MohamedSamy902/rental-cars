# وثائق API — RPM Rental Cars

| البند | القيمة |
|--------|--------|
| الإصدار | ١٫١ |
| التاريخ | ٢٩ أكتوبر ٢٠٢٦ |
| القاعدة | `https://{host}/api` |
| المصادقة | Laravel Sanctum — Bearer Token |
| اللغة | رسائل الخطأ والعقود عربية |
| العملة | مبالغ صحيحة بالجنيه (قروش = لا — أعداد صحيحة) |

> مصدر الحقيقة للتنفيذ: `backend/routes/api.php` + Controllers تحت `backend/app/Http/Controllers/Api/`.  
> البيزنس يُنفَّذ في Services فقط — انظر `docs/معايير-المشروع-الملزمة.md` قسم ز + ن.

---

## ١) اتفاقيات عامة

### ١٫١ Headers
```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer {token}   # لكل المسارات عدا POST /login
```

### ١٫٢ أشكال الاستجابة
| الحالة | المعنى | الشكل الشائع |
|--------|---------|---------------|
| `200` | نجاح | `{ "data": ..., "message"?: "..." }` |
| `201` | إنشاء | نفس أعلاه |
| `401` | غير مصادق | `{ "message": "..." }` |
| `403` | ممنوع / فيتشر مطفأ | `{ "message": "..." }` |
| `404` | غير موجود | |
| `422` | فاليديشن أو قاعدة بيزنس | `{ "message": "...", "errors"?: { "field": ["..."] } }` |

### ١٫٣ Pagination (حيث ينطبق)
```json
{
  "data": [ ... ],
  "meta": { "current_page": 1, "last_page": 3, "total": 120 }
}
```
Query شائع: `?per_page=50&page=1&search=...`

### ١٫٤ المبالغ والتواريخ
- المبالغ: **integer** بالجنيه المصري (بدون كسور).
- التواريخ: ISO-8601 أو `YYYY-MM-DD` / `datetime-local` حسب الحقل.
- الحالات: قيم إنجليزية ثابتة في JSON (`pending`, `active`…) مع تسميات عربية في الواجهة.

---

## ٢) المصادقة والصلاحيات

### `POST /login` — عام
**Body**
```json
{ "login": "admin@rpm.local", "password": "password" }
```
**Response `200`**
```json
{
  "token": "1|...",
  "session_minutes": 43200,
  "user": {
    "id": 1,
    "name": "مدير النظام",
    "email": "admin@rpm.local",
    "role": "مدير أعلى",
    "role_name": "super_admin",
    "permissions": ["vehicles.view", "contracts.approve", "..."],
    "is_integrator": true
  }
}
```
`session_minutes` الافتراضي `43200` (٣٠ يوماً) ما لم يُضبط `users.session_minutes`. التوكن يعتمد على `expires_at` ويُمدَّد عند النشاط.

### `GET /me` — مصادق
نفس كائن `user` أعلاه. يمدّد `expires_at` للجلسة النشطة عند الحاجة.

### `POST /logout` — مصادق
يلغي التوكن الحالي. `{ "message": "تم تسجيل الخروج." }`

**ملاحظات صلاحيات**
- الكتالوج: `App\Support\PermissionCatalog` (مفاتيح `module.action`).
- `is_integrator = true` فقط لدور `super_admin` (لوحة المُدمج).
- حالياً الصلاحيات تُرجَع للفرونت؛ **لا يوجد middleware API يفرضها على كل مسار** (فجوة أمنية موثَّقة في المراجعة).

---

## ٣) لوحة اليوم

### `GET /dashboard`
```json
{
  "center_name": "...",
  "occupancy_pct": 40,
  "fleet_total": 4,
  "fleet_status": { "available": 1, "reserved": 1, "rented": 1, "maintenance": 1, "out_of_service": 0 },
  "kpis": {
    "available": 1, "rented": 1, "returning_today": 1,
    "expected_revenue": 0, "customers": 3,
    "active_contracts": 1, "open_work_orders": 1,
    "open_violations": 0, "low_stock": 0
  },

  "tasks": [{ "id": 1, "title": "...", "subtitle": "...", "status": "active", "at": "..." }],
  "important_tasks": [
    {
      "id": "contract_pending:12",
      "rule": "contract_pending",
      "severity": "critical",
      "title": "اعتماد حجز معلّق · C-12",
      "subtitle": "عميل · ماركة موديل · لوحة",
      "href": "/contracts/12",
      "due_on": "2026-11-05"
    }
  ],
  "fleet_prep": { "horizon_days": 5, "days": [], "totals": {} },
  "daily_cash": {
    "date": "2026-11-08",
    "totals": { "in": 1500, "out": 500, "net": 1000, "count": 3 },
    "entries": [
      {
        "id": "payment:1",
        "source": "payment",
        "direction": "in",
        "amount": 1500,
        "title": "قبض إيجار / دفعة عقد",
        "subtitle": "…",
        "method": "نقدي",
        "at": "…",
        "href": "/contracts/12"
      }
    ]
  },
  "revenue_trend": {
    "week": [{ "label": "جمعة", "value": 1500 }],
    "month": [{ "label": "أسبوع 1", "value": 4000 }],
    "year": [{ "label": "نوفمبر", "value": 12000 }]
  },
  "unread_notifications": 1
}
```

`revenue_trend` = صافي قيود الدخل المعترف بها (`4000` + `4100–4400`) لآخر ٧ أيام / ٤ أسابيع / ١٢ شهراً — أو `null` بلا صلاحية مالية. `daily_cash.totals` يغطي **كل** حركات اليوم؛ `entries` محدودة للعرض.

`fleet_prep.groups.maintenance` ليوم «اليوم» = كل أوامر الشغل المفتوحة/`in_progress`؛ للأيام التالية = المجدولة بـ `next_service_on`. صف الصيانة يتضمن `href` = `/maintenance/vehicles/{id}` و`due_on` (موعد `next_service_on` أو تاريخ الصف).

صفوف `pickups` / `returns` وأعدادها تُحذف بلا `contracts.view`. `customer` و`customer_phone` يُصفَّران بلا `customers.view`. صلاحية العملاء وحدها لا تُظهر مواعيد العقود. عنوان صيانة «تبديل بسبب عطل» يُخفي رقم العقد بلا `contracts.view`. `kpis.returning_today` = عقود نشطة `planned_ends_at` ≤ نهاية اليوم (اليوم + متأخر) ويكون `null` بلا `contracts.view`.

هوية المالك والمبلغ الشهري على العربية: الاسم/الهاتف/`owner_id` مع `owners.view`؛ المبلغ مع `owners.view` أو `reports.view` أو `accounting.view`. تاريخا عقد المالك يبقيان.

`daily_cash` سجل حركة فلوس اليوم (دفعات + مصروفات) حسب صلاحيات `payments.view`/`accounting.view` و`expenses.view` — أو `null` إن لا صلاحية. بلا `contracts.view` يُحذف رقم العقد وعبارة `عقد #المعرّف` من التفصيل (تبقى «دفعة عقد»)، ويصبح `href` للعقد `null`. رابط قبض/رد التأمين هو `/contracts/{contract_id}` وليس معرّف التأمين.

`important_tasks` قائمة مهام تشغيلية للوحة اليوم (حد أقصى ٢٠)، مرتّبة **بتحصيل المتبقي أولاً** ثم بالحرج ثم التاريخ، ومفلترة بصلاحيات المستخدم الحالي:

| `rule` | صلاحية | متى يظهر |
|--------|--------|----------|
| `contract_balance` | `payments.create` | متبقي بإستحقاق `balance_due_on` — متأخر أو خلال يومين حتى السداد · يظهر أولاً في الهوم بسكشن «تحصيل مستحق» · مخفي عمن لا يملك صلاحية إضافة الدفعات |
| `contract_overdue` / `contract_pending` / `contract_pickup` / `contract_return` | `contracts.view` | استلام متأخر · حجز معلّق · تسليم/استلام اليوم |
| `work_order_open` / `maintenance_due` | `maintenance.view` أو `vehicles.view` | أمر شغل مفتوح · صيانة مستحقة خلال ٧ أيام |
| `license_expiring` | `vehicles.view` | رخصة تسيير ≤ ٣٠ يوماً |
| `sim_recharge` | `vehicles.view` | شحن شريحة تتبع ≤ ١٤ يوماً |
| `owner_agreement_end` | `vehicles.view` أو `owners.view` | عقد مالك ≤ ٣٠ يوماً |
| `violation_open` | `violations.view` | مخالفة غير مدفوعة/مؤكّدة |
| `low_stock` | `inventory.view` | صنف تحت حد التنبيه |

---

## ٤) الإعدادات

### `GET /settings/tenant`
يعيد صف `tenant_settings` كاملاً:
- `center_name`, `logo_path`, `print_footer`
- `multi_branch`, `inventory_mode` (`unified` | `per_branch`)
- `colors` (object)
- `feature_flags` (object boolean)
- `operational` (object تشغيل يومي)

### `PUT /settings/tenant`
**Body (جزئي مسموح)**
```json
{
  "center_name": "شركة آر بي إم للتأجير",
  "print_footer": "نسخة داخلية",
  "multi_branch": false,
  "inventory_mode": "unified",
  "colors": { "brand": "#0D9488" },
  "feature_flags": { "showroom": true, "petty_cash": true },
  "operational": {
    "default_daily_km": 200,
    "excess_km_rate": 5,
    "currency": "EGP",
    "require_handover_signature": true,
    "require_return_signature_always": false
  }
}
```
**Response:** `{ "data": {...}, "message": "تم حفظ إعدادات الشركة." }`

> مفاتيح `block_expired_license` / `block_expired_vehicle_docs` ملغاة — لا تمنع إنشاء/اعتماد العقد.  
> فيتشر فلاج / تعدد فروع / ألوان = لوحة المُدمج فقط في الواجهة.  
> API لا يفرّق بعد بين مُدمج ومدير معرض على هذا المسار (فجوة موثَّقة).

---

## ٥) الموظفون والصلاحيات

### مستخدمو النظام
| Method | Path | وصف |
|--------|------|-----|
| GET | `/staff` | قائمة + `summary` + pagination — `?search=&active=&role_id=` |
| POST | `/staff` | إنشاء مستخدم |
| PUT | `/staff/{user}` | تحديث |

**POST /staff Body** — `phone` إلزامي · `email` اختياري (`null` مسموح)
```json
{
  "name": "أحمد",
  "phone": "0100...",
  "email": null,
  "password": "secret123",
  "role_id": 1,
  "employee_id": null,
  "is_active": true,
  "session_minutes": 43200,
  "create_employee": true,
  "job_title": "مبيعات",
  "hired_on": "2026-01-01",
  "base_salary": 5000
}
```

### الموظفون (HR سجل تشغيلي)
| Method | Path |
|--------|------|
| GET | `/employees/lookup` | `{id,name,job_title}` نشطون — **سوبر أدمن فقط**؛ غير ذلك `data: []` |
| GET | `/employees` | قائمة مصفحة `?search=&status=` |
| GET | `/employees/{employee}` | ملف كامل (حساب · سلف · عهدة · رواتب · تقييمات) — واجهة `/staff/:id` |
| POST | `/employees` | إنشاء |
| PUT | `/employees/{employee}` | تحديث |

### الأدوار
| Method | Path |
|--------|------|
| GET | `/roles` | أدوار + كتالوج صلاحيات مجمّع حسب module |
| POST | `/roles` | `{ "name", "label" }` |
| PUT | `/roles/{role}/permissions` | `{ "permission_ids": [1,2,3] }` |

---

## ٦) المركبات

| Method | Path | وصف |
|--------|------|-----|
| GET | `/vehicles` | قائمة العربيات النشطة فقط + summary — العربية `is_active=false` لا تظهر في القائمة ولا البحث ولا التبويبات · كل صف يتضمن `primary_photo_url` · `owner_id=` فلتر بالمالك · `status=available\|reserved\|rented` مع `from`/`to` (تقاطع عقود النافذة) · بلا فترة: **محجوز = أي معلّق/معتمد حتى لو البداية بكرة** · متاح يستبعد أي معلّق/معتمد/نشط · مؤجر=نشط · `sort=id_desc\|id_asc\|plate_asc\|plate_desc\|brand_asc\|daily_rate_asc\|daily_rate_desc` · `status=expiring&within_days=N` · `sim_recharge` · `license_expiring` · `owner_agreement_expiring` |
| POST | `/vehicles/{id}/sim-recharge` | `{ amount, recharged_on?, next_recharge_on, notes? }` — يسجّل شحن الشريحة + سجل |
| GET | `/vehicles/{id}/sim-recharges` | سجل شحنات الشريحة |
| GET | `/vehicles/catalogs` | ماركات + بيانات الإضافة + `next_code` |
| POST | `/vehicles/brands` | إضافة ماركة للقائمة الرئيسية من نموذج العربية |
| POST | `/vehicles` | إضافة (كود تلقائي · لوحة مقسومة · مالك مضمّن اختياري) |
| GET | `/vehicles/{vehicle}` | تفاصيل + accessories + documents |
| GET | `/vehicles/{vehicle}/monthly-summary?months=12` | (حتى ٣٦ شهراً؛ كل الأشهر ترجع مع `has_activity`؛ الواجهة تطلب من أكتوبر ٢٠٢٦ حتى الآن وتعرضها في تاب «الشهور») ملخص شهري: أيام إيجار · `amounts_total` (مجموع المبالغ = إيجار + رسوم) · `revenue` (مستحق) · `received` (مستلم فعلاً: قبض − مردود) · `uncollected` (غير مستلم) · صيانة · مصاريف · `owner_cost` (مستحق المالك) · `profit` = مجموع المبالغ − صيانة − مصاريف − مالك سواء استُلم أو لا + تفاصيل العقود/الصيانة/المصروف |
| POST | `/vehicles/{vehicle}/share` | نص واتساب + رابط بطاقة عامة موقّعة (أسعار · صور `vehicle_photos`) · صلاحية ١٤ يوماً |
| GET | `/public/vehicles/share` | صفحة HTML عامة موقّعة بلا لوجين (`id` + `signature`) |
| PUT | `/vehicles/{vehicle}` | تعديل (الكود الداخلي غير قابل للتغيير) · `is_active=false` يوقف العربية ويخفيها من التشغيل · مرفوض إن وُجد عقد معلّق/معتمد/مؤجر · عند تغيير رخصة التسيير (تاريخ/صورة) تُؤرشف السابقة تلقائياً ثم تُكتب الجديدة |
| DELETE | `/vehicles/{vehicle}` | أرشفة ناعمة (apiResource) |
| POST | `/vehicles/{vehicle}/documents` | مستند (`type` · `document_number` · وش/ضهر · تواريخ) |
| PUT | `/vehicles/{vehicle}/documents/{id}` | تحديث؛ رخصة تسيير مع `archive_previous` تؤرشف السجل القديم (يشمل رقم الرخصة) |
| GET | `/vehicles/{vehicle}/document-history` | سجل الرخص/المستندات المؤرشفة |
| POST | `/vehicles/{vehicle}/accessories` | مستلزم |

**حالات مشتقة `status`:** `available` | `reserved` | `rented` | `maintenance` | `out_of_service`

**POST /vehicles — حقول أساسية**
`plate_letters` + `plate_numbers` (أو `plate` موحّد للتوافق) · `brand` · `model` · `year` · `category` · `fuel_type` · `odometer` · `daily_rate` · `default_deposit` · **`chassis_number` (مطلوب)**  
الكود: يُولَّد تلقائياً إن لم يُرسل.  
اختياري: `engine_number`, `tracker_*`, `color`, `transmission`, `notes`, `is_active`, `owner_id`, `owner_monthly_amount`, `owner_agreement_starts_on`, `owner_agreement_ends_on`, `owner_inline{full_name,phone,nationality,national_id,id_front_path,id_back_path,…}`, `addon_ids[]`, `photo_media_ids[]` (حتى ١٢ · صور معرض `vehicle_photos`)، `license{has_license,document_number,issued_on,expires_on,file_path,file_path_back,notes}` — عند ربط مالك تُرجع الاستجابة أيضاً `owner_agreement` (عقد إدارة وتشغيل متعدد الصفحات مملوء ببيانات الشركة/المالك/العربية) للطباعة. `GET /vehicles/{id}/owner-agreement/print`  
`owner_inline`: عند الإنشاء المضمّن يلزم الهاتف + الرقم القومي + وش/ضهر البطاقة.  
**ملغى:** `rental_priority` · قائمة الانتظار · `fuel_level` في الفحص.

**POST documents**
```json
{ "type": "رخصة تسيير", "file_path": "manual/...", "issued_on": "2025-01-01", "expires_on": "2027-01-01", "notes": null }
```

**PUT documents (تجديد رخصة)**
```json
{ "type": "رخصة تسيير", "issued_on": "2026-01-01", "expires_on": "2027-01-01", "archive_previous": true }
```

**POST accessories**
```json
{ "name": "طفاية حريق", "default_qty": 1, "required_each_rental": true }
```

### `GET /qr?type=vehicle&id={id}` أو `type=customer`
```json
{ "data": { "qr": "https://.../qr/vehicles/1", "label": "هيونداي إلنترا · أ ب ج 1234" } }
```

أصل الرابط = `PUBLIC_APP_URL`، أو `APP_URL` إن لم يكن `localhost` / `127.0.0.1`. لا يُؤخذ من ترويسة الطلب. `type=customer` يبقى خلف `customers.view`.

عند إنشاء عقد: **`payment_amount` مطلوب ≥ ٠** (صفر مسموح — المتبقي كله على العميل) ولا يتجاوز إجمالي الإيجار التقديري. عند **صفر مدفوع** فـ`balance_due_on` إلزامي في الـAPI؛ عند دفعة جزئية (>0) الواجهة تلزم التاريخ والـAPI يقبله اختيارياً للتوافق. عند السداد الكامل يُمسح الحقل تلقائياً. التسليم والإقفال مسموحان والمتبقي لسه على العميل.

### `GET /public/vehicles/{id}/qr-card` (عام — بلا توكن)
بطاقة الزائر بعد مسح QR: شركة (`name` · `tagline` · `phone` · `address` · لوجو عام إن وُجد · سوشيال) + `current_renter` (اسم/هاتف) عند عقد `active` فقط، وإلا `is_rented: false` بلا رسالة «غير مؤجرة». إن نقص الهاتف/العنوان في الإعدادات تُستخدم قيم `config/rpm.php` الاحتياطية. يتضمن `credit` (اسم المطوّر + واتساب). بلا أرقام قومية ولا مبالغ.

---

## ٧) العملاء

| Method | Path |
|--------|------|
| GET | `/customers` | `?search=&status=active|blacklist&per_page=` |
| POST | `/customers` | تسجيل |
| GET | `/customers/{customer}` | ملف + عقود بأرصدة + `accounts` + `credit_ledger` |
| PUT | `/customers/{customer}` | تعديل / قائمة سوداء |
| DELETE | `/customers/{customer}` | أرشفة ناعمة |

**GET `/customers/{customer}` extras**
- `data.contracts[]`: `total` · `paid` · `remaining` · `final_total` · `period_rent` · `balance_due_on` (بالإضافة للكود/الحالة/العربية/التواريخ)
- `data.accounts`: `contracts_total` · `payments_in` · `open_receivable` · `credit_balance`
- `data.credit_ledger[]` / جذر `credit_ledger`: حركات الرصيد الدائن (`direction` · `amount` · `reason` · `moved_at`)

**POST Body**
`full_name`, `phone` (مصر أو دولي E.164 مثل `+9665…`), `nationality`, `birth_date`, `license_number`, `license_expires_on`  
اختياري: `phone_alt`, `email`, `national_id`, `national_id_issued_from`, `national_id_issued_on`, `national_id_expires_on`, `passport_number`, `passport_expires_on`, `address`, `notes`, `national_id_image_path`, `license_image_path`

> `nationality` نص حر (أي جنسية مكتوبة، حد أقصى 80 حرفاً؛ الاقتراحات في الواجهة اختيارية فقط). `national_id` يقبل أي نص حر (رقم قومي مصري أو هوية أجنبية أو جواز) بحروف وأرقام بلا صيغة إلزامية.  
> `national_id_issued_on` شهر وسنة فقط: يقبل `YYYY-MM` أو `YYYY-MM-DD` ويُخزَّن دائماً كـ `YYYY-MM-01`؛ العرض/الطباعة `MM/YYYY` بلا يوم.

> مسارات الصور تُملأ عادةً من `POST /media` (مثل `/media/{id}/file`) — التخزين محلي خاص بلا CDN خارجي.

**PUT قائمة سوداء**
```json
{ "status": "blacklist", "blacklist_reason": "تأخير سداد متكرر" }
```
إعادة تنشيط: `{ "status": "active" }`

> إنشاء عقد يرفض العميل بحالة `blacklist` أو `blacklisted`.

---

## ٨) العقود والحجوزات (دورة الحياة)

| Method | Path | الحالة المتوقعة |
|--------|------|------------------|
| GET | `/contracts` | قائمة + summary + `ledger` مختصر — `vehicle.primary_photo_url` · `?status=&search=&tab=upcoming\|handover_today\|overdue_handover\|due_receive\|with_balance` · `from`/`to` (YYYY-MM-DD · تقاطع مع نافذة الإيجار على كل التابات) · `sort=id_desc\|id_asc\|starts_at_asc\|starts_at_desc\|ends_at_asc\|ends_at_desc` (صريح يتجاوز ترتيب التاب) (`due_receive` = نشط يحتاج استلام: متأخر أو اليوم أو بكرة · مرتّب بالأقدم · `overdue_handover` = تسليم فائت أو استلام متأخر · `with_balance` = متبقي على العميل) |
| POST | `/contracts` | إنشاء → `pending` |
| GET | `/contracts/{id}` | تفاصيل + deposit + inspections + `return_km_basis` (`prior_driven_km` · `segment_start_odometer`) لتقدير كيلو الزيادة عند الاستلام |
| POST | `/contracts/{id}/approve` | → `approved` + تثبيت أسعار |
| POST `/contracts/{id}/pricing` | سوبر أدمن فقط (`contracts_edit.execute`) — تعديل أسعار/بيانات عقد غير ملغي بنفس مفهوم الإضافة. سعر اليوم × أيام العقد يملأ إيجار المدة، وإيجار مدة مكتوب يُعتمد ويحدّث سعر الشريحة. الإجمالي والمتبقي وقيود الإيجار/الإقفال تتبع الرقم الجديد |
| POST | `/contracts/{id}/vehicle-value` | تحديث التزام ثمن العربية (نص حر) قبل التسليم · سوبر أدمن · `contracts_edit.execute` |
| POST | `/contracts/{id}/handover` | → `active` + فحص تسليم · `contracts.update` (تسليم/استلام فقط — ليس تعديل العقد) |
| POST | `/contracts/{id}/return` | → `completed` + إجمالي نهائي · `contracts.update` |
| POST | `/contracts/{id}/cancel` | → `cancelled` (قبل التسليم) |
| POST | `/contracts/{id}/extend` | تمديد المدة داخل نفس العقد |
| POST | `/contracts/{id}/swap` | إغلاق قديم + عقد بديل |
| POST | `/contracts/{id}/deposit` | قبض تأمين |
| POST | `/contracts/{id}/deposit/deduct` | خصم من التأمين |
| POST | `/contracts/{id}/deposit/return` | رد متبقي |
| GET | `/contracts/{id}/print` | بيانات الطباعة |
| POST | `/contracts/{id}/invoice/share` | تجهيز نص واتساب + رابط فاتورة موقّع (`share_url` · `message_text` · `expires_in_days`) — التوقيع حتى شهر بعد نهاية الإيجار · الفاتورة تضم مخالفات العقد وأسعارها في الإجمالي · صلاحية `contracts.print` |
| GET | `/public/contracts/invoice` | صفحة HTML عامة للفاتورة (`rpm-invoice-v3` · بلا شريط صلاحية ظاهر · بلا لوجين · مخالفات حية · تذييل «تم الإنشاء بواسطة محمد سامي» بواتساب المنصّة) |
| DELETE | `/contracts/{id}` | حذف ناعم + cascade مالي/تشغيلي — **سوبر أدمن فقط** (`integrator`) |
| POST | `/contracts/soft-purge-all` | مسح كل العقود ناعماً + أوامر الشغل المتبقية — جسم `{ "confirm": "حذف الكل" }` · سوبر أدمن فقط |

### POST /contracts
المدة تُرسل بـ`duration_days` (١–٣٦٥٠) مع `starts_at` (تاريخ البداية) والخادم يحسب `planned_ends_at = starts_at + N يوم` ويثبّت `rental_day_basis=handover_24h` و`booked_days`. الساعة الفعلية وتاريخ الانتهاء النهائي يُثبَّتان عند `POST …/handover` (٢٤ ساعة لكل يوم؛ يُرفض التسليم إن تعارضت النافذة الجديدة مع حجز آخر). الإرسال القديم بـ`planned_ends_at` بلا `duration_days` يبقى مدعوماً بأساس `calendar_inclusive`.
```json
{
  "customer_id": 1,
  "vehicle_id": 2,
  "guarantor_customer_id": null,
  "starts_at": "2026-11-01T00:00:00",
  "duration_days": 5,
  "daily_rate": 1000,
  "daily_km_allowance": 200,
  "excess_km_rate": 5,
  "deposit": 3000,
  "deposit_currency": "دولار",
  "min_days": 2,
  "discount": 0,
  "other_fees": 0,
  "other_fees_description": null,
  "has_delivery_service": true,
  "delivery_service_fee": 1000,
  "delivery_service_notes": "تسليم مطار القاهرة",
  "include_vehicle_value_obligation": true,
  "vehicle_value_text": "50% من قيمة السيارة وهو مبلغ وقدره 500.000 فقط خمسمائة ألف جنيه",
  "payment_amount": 1000,
  "payment_method": "cash",
  "balance_due_on": "2026-11-03",
  "notes": null
}
```
`payment_amount` مطلوب (≥ ٠) ولا يتجاوز إجمالي العقد التقديري (`أيام × daily_rate + رسوم التسليم + رسوم أخرى − خصم`). سالب أو أكبر من الإجمالي = 422. **صفر** بدون `balance_due_on` = 422.  
`include_vehicle_value_obligation` اختياري (افتراضي false). عند `true` يجب `vehicle_value_text` نص حر غير فارغ (≤ ٥٠٠) يُجمَّد على العقد ويظهر في العقد/الإقرار؛ عند `false` يختفي بند الثمن بالكامل من الطباعة.

### POST /contracts/{id}/vehicle-value
`contracts_edit.execute` · سوبر أدمن فقط — لحالات `pending`/`approved` فقط:
```json
{ "include_vehicle_value_obligation": true, "vehicle_value_text": "قيمة السيارة وهو مبلغ وقدره 1000.000 فقط مليون جنيه" }
```
لا يمسّ `purchase_value_estimate` على العربية.

### POST …/approve
بدون body. يتحقق من تعارض الحجز وعقد المالك إن وُجد. **لا** يُرفض الاعتماد بسبب انتهاء رخصة العميل أو مستندات/رخصة العربية.

### POST …/handover
```json
{
  "odometer_out": 18200,
  "notes": null,
  "signature_data": "data:image/png;base64,...",
  "accessories": [
    { "name": "مثلث تحذير", "expected_qty": 1, "actual_qty": 1, "ok": true }
  ],
  "damages": [
    { "position": "الصدام الأمامي", "description": "خدش قديم" }
  ]
}
```
التوقيع إلزامي افتراضياً (`operational.require_handover_signature`). بلا `fuel_level`.

### POST …/return
```json
{
  "odometer_in": 18600,
  "returned_at": null,
  "damage_fee": 100,
  "excess_km_amount": 800,
  "late_fee_amount": 1000,
  "period_rent_amount": 22000,
  "notes": null,
  "signature_data": "...",
  "accessories": [],
  "damages": [{ "position": "الباب", "description": "خدش جديد" }]
}
```
التوقيع إلزامي عند أضرار / نقص مستلزمات / `damage_fee > 0` أو إن فُعّل الإلزام الدائم.  
`excess_km_amount` اختياري: **إجمالي رسوم كيلو الزيادة النهائي** إن أُرسل. لا تُضاف إليه `prepaid_excess_km_amount` مرة ثانية. إن غاب يُحسب تلقائياً = مبلغ الباقة المدفوعة مقدماً + الكم الزائد القابل للتحصيل × السعر المثبّت. كمية `excess_km` تبقى من العداد دائماً.

**الإجمالي النهائي (Service):**  
`إيجار المدة − خصم + (إن أُرسل excess_km_amount: إجمالي رسوم الزيادة المرسل وحده · إن غاب: مبلغ الباقة المدفوعة مقدماً + الزيادة الإضافية المحسوبة) + أضرار + رسوم تأمين تشغيل + رسوم أخرى + خدمة تسليم واستلام`  
الوديعة **خارج** الإجمالي. لا فرق وقود. لأي أساس عدّ (`handover_24h` / `calendar_inclusive` / `elapsed_24h`): `period_rent_amount` اختياري = إيجار المدة النهائي؛ إن غاب يُحسب من أيام الحجز/الاستخدام **حتى النهاية المخططة فقط** (التأخير لا يمدّد أيام الإيجار). `late_fee_amount` اختياري عند الاستلام بعد `planned_ends_at` = رسوم التأخير النهائية؛ **إن غاب = 0** (لا تُفرض تلقائياً من أيام التأخير × السعر)؛ إن أُرسل > 0 يُضاف لـ`other_fees` ويُحفظ في `late_fee_amount`؛ `tagged_late_days` يُوسم للمتابعة فقط.

### POST …/correct-return
تصحيح عقد **مكتمل** بعد غلط إدخال عداد العودة أو مبلغ كم الزيادة — **سوبر أدمن فقط** (`integrator`):
```json
{ "odometer_in": 10600, "excess_km_amount": 0, "notes": "تصحيح غلط إدخال" }
```
يعيد حساب `excess_km` من العداد، يحدّث `final_total`، ويُرحّل قيداً تعويضياً `contract_close_excess_adj:{id}:{timestamp}` على حساب `4100` (بلا إعادة كتابة قيد الإقفال). `excess_km_amount` اختياري: إن أُرسل فهو **إجمالي رسوم زيادة الكيلومترات** ولا تُضاف إليه الباقة مرة ثانية؛ إن غاب يُحسب كإجمالي = مبلغ الباقة + الزيادة المحسوبة من العداد والسعر المثبّت. الزر في تفاصيل العقد للمُدمج فقط.

### POST …/cancel
```json
{ "reason": "طلب العميل" }
```

### POST …/extend
```json
{ "extension_days": 30, "period_rent": 45000 }
```
أو `{ "planned_ends_at": "…", "period_rent": 22000 }`. يطيل **نفس** العقد (بلا عقد جديد). `period_rent` = إيجار **مدة التمديد فقط**؛ إيجار المدة السابقة يبقى ويُجمع عليه ثم يُعكس الإجمالي على `frozen_*`. `rent_basis` يثبت إلا إن المدة المضافة وحدها فترة كاملة أعلى. سجل في `extension_history`.

### POST …/swap
```json
{
  "replacement_vehicle_id": 3,
  "odometer_in": 18600,
  "odometer_out": 5000,
  "planned_ends_at": null,
  "damage_fee": 0
}
```

### وديعة
```json
// deposit
{ "amount": 3000, "method": "cash", "receipt_number": "R-1", "collection_ref": null }
// deduct
{ "reason": "أضرار", "amount": 100 }
// return
{ "method": "cash", "receipt_number": "R-RET-1" }
```

### GET …/print
```json
{
  "data": {
    "tenant": { "center_name": "...", "print_footer": "..." },
    "contract": { /* علاقات كاملة: customer, vehicle.documents, accessories, deposit, inspections.damages */ }
  }
}
```

---

## ٩) وضع المعرض · إخطار القسم · السجل

### `GET /showroom`
يتطلب `feature_flags.showroom !== false`.  
يعيد السيارات **المتاحة فقط** بلا أسعار:
```json
{
  "data": {
    "center_name": "...",
    "vehicles": [
      { "id": 1, "brand": "هيونداي", "model": "إلنترا", "year": 2023, "category": "اقتصادي", "fuel_type": "بنزين", "status": "available", "available": true }
    ]
  }
}
```

### `GET /department-notice`
Query: `filter=all|one|today|week|range`  
- `one` → `customer_id`  
- `range` → `from` & `to` (dates)  
يعيد `statements[]` لطباعة **بيان سيارة مؤجرة** (مستأجر · قومي · نوع/رقم السيارة · مدة · تواريخ · عنوان · ملاحظات) مع ترويسة المفوض والهواتف.  
يتطلب `feature_flags.department_notice !== false`.

### `GET /audit-logs`
آخر سجلات `audit_logs` بجمل عربية + خيارات فلترة.

Query:
- `limit` (1–200، افتراضي 50)
- `user_id` — مستخدم نفّذ الحركة
- `action` — مفتاح نوع الحدث (مثل `handover` · `created`)
- `date_from` / `date_to` — تاريخ `YYYY-MM-DD` على `created_at`

الاستجابة: `{ data: [{ …, summary, user_name, user_role_title, user_phrase }], meta: { users: [{id,name,role_title,label}], actions: [{value,label}], filters } }`.

`summary` بصيغة عربية: «قام {الدور/المسمى} ({الاسم}) ب…» — يُفضَّل `employee.job_title` ثم تسمية الدور السردية.

---

## ١٠) العهدة النقدية

| Method | Path |
|--------|------|
| GET | `/petty-cash` |
| GET | `/petty-cash/{account}` | ملف عهدة: `account` + `summary` (حد · تغذية · منصرف · مرتجع · رصيد · `last_cleared_on`) + `ledger[]` موحّد زمنياً (تغذية/مصروف/صيانة/تسوية/تصفية) مع عربية وروابط وأرصدة بعد الحركة — الملخص الظاهر بعد آخر تصفية |
| POST | `/petty-cash` | `{ employee_id, balance?, topup_amount?, moved_on?, notes? }` — لا يوجد حد أقصى (`limit_amount` يقبل للتوافق لكنه بلا أثر) |
| POST | `/petty-cash/{account}/move` | `{ type: topup\|spend\|adjust\|return, amount, notes? }` |
| CLI | `php artisan petty-cash:repair-expense-links` | `--dry-run` / `--apply` / `--debit-orphans` — توضيح مصروفات يتيمة بلا حركة خصم (ك٫١: إلغاء علم العهدة افتراضياً) |
| CLI | `php artisan expenses:backfill-from-petty-spends` | `--dry-run` / `--apply` — مرآة صرف العهدة بلا `expense_id` كصفوف في `/expenses` (بلا خصم إضافي؛ يُشغَّل من post-deploy) |
| CLI | `php artisan accounting:review-report` | `--month=YYYY-MM` `--json` — قراءة فقط: يقيس حجم كل ملاحظة محاسبية ويقارن أرقام الشهر بين الشاشات |
| CLI | `php artisan accounting:audit-integrity` | `--strict` يرجّع فشلاً عند أي ملاحظة (يُشغَّل من النشر) |
| CLI | `php artisan payroll:carry-unpaid` | معاينة افتراضياً — `--apply --force` لترحيل رواتب معتمدة غير مصروفة |
| POST | `/petty-cash/{account}/clearance` | `{ moved_on?, notes?, balance_after? }` — تصفية عهدة وبدء عدّ جديد؛ `balance_after` اختياري (افتراضي = المتبقي الحالي فيبقى معه؛ `0` = استلام الكل للصندوق؛ أكبر من المتبقي = إبقاء + تغذية إضافية)؛ مرفوض إن كان الرصيد سالباً |

`spend` و`return` يرفضان إن المبلغ > الرصيد (`422`). `return` = رد/تسوية نقدية تخصم من الرصيد.

---

## ١١) الحسابات والدفعات

| Method | Path |
|--------|------|
| GET | `/accounting/overview` | شهور (إيرادات · رسوم · `payments_in` · `uncollected` · مصروفات · `net_operating` نقدي · عقود مكتملة) · حسابات · مقبوضات |
| GET | `/accounting/daily-cash?date=` | حركة فلوس يوم (قبض · مصروف · راتب · مالك) — افتراضي تاريخ اليوم |
| GET | `/accounting/months/{year}/{month}` | دفتر الشهر: إيجار · رسوم · مصروفات · مدفوعات عملاء · رواتب/ملاك حسب `for_month` · مخالفات متابعة |
| POST | `/accounting/lock-month` | **ملغى** → 422 |
| POST | `/accounting/reopen-month` | **ملغى** → 422 |
| GET | `/accounting/payments` | آخر ١٠٠ |
| POST | `/accounting/payments` | حركة — `credit`/`deposit` و`link_type=vehicle` وتاريخ مستقبلي مرفوضة؛ `out` على عقد ≤ صافي مدفوعه؛ لا مقبوضات على عقد ملغي (ن٫٢٨) |

**POST payment**
```json
{
  "amount": 500,
  "method": "cash",
  "direction": "in",
  "paid_at": null,
  "reference": null,
  "link_type": "contract",
  "link_id": 1,
  "notes": null
}
```

### `GET /reports/summary`
KPIs: ذمم · مدفوعات · عقود · أسطول · إيجار حسب الشهر · مخالفات مفتوحة · `occupancy_pct` (أيام مؤجّرة ÷ سعة الفترة) · …

### تقارير P1 (١٥٫٦)
| Method | Path | ملاحظة |
|--------|------|--------|
| GET | `/reports/profitability-compare?month=YYYY-MM` | مقارنة ربحية شهر بشهر (أسطول + سيارات) |
| GET | `/reports/trial-balance?from=&to=` | ميزان مراجعة |
| GET | `/reports/income-statement?from=&to=` | قائمة دخل |
| GET | `/reports/payment-methods?from=&to=` | أرصدة طرق الدفع |
| GET | `/reports/customers/{customer}/statement` | كشف عميل + `credit_balance` |
| GET | `/reports/petty-cash-balances` | أرصدة العهدة |

`GET /dashboard` يضمّن `occupancy_pct` بنفس المعادلة و`profitability_compare` جاهزة لضغطة واحدة.

---

## ١٢) الصيانة والمخزون

### أوامر الشغل
| Method | Path |
|--------|------|
| GET | `/work-orders?status=&search=&vehicle_id=&due_soon=&has_oil=&view=oil&tab=oil\|upcoming` | قائمة أوامر (بلا مبالغ) أو جدول زيت لكل عربية (`view=oil`) |
| POST | `/work-orders` | فتح |
| POST | `/work-orders/{id}/close` | إغلاق + FIFO |

`view=oil` / `tab=oil|upcoming`: صف لكل عربية نشطة · `last_oil_change_on` · `next_oil_on` · `next_oil_odometer` · `oil_due_soon` · `summary.oil_due_soon` / `with_oil_history` · اختياري `vehicle_id` لصف عربية واحدة (صفحة `/maintenance/vehicles/{id}`). قائمة الأوامر تُرجع `items[]` و`has_oil_change` بلا `parts_cost`/`labor_cost`. على صفحة العربية: `vehicle_id` + `due_soon=1` = أوامر بصيانة تالية مستحقة (≤٧ أيام أو ضمن ٢٬٠٠٠ كم من العداد) · `has_oil=1` = أوامر فيها بند زيت موتور.

**POST work-order** — بنود جاهزة في الواجهة (زيت موتور · فلتر زيت موتور · زيت فتيس · فلتر زيت فتيس · فلتر هوا · فلتر تكيف · فلتر بنزين · بيوجوهات · سير مجموعه · إطارات أو كاوتش) مع بند حر. مصدر القطع: `stock` مع صنف، أو `purchase` من عهدة بمبلغ، أو **بلا تكلفة** (`purchase` بمبلغ ٠ / بدون رقم — بلا خصم عهدة).

```json
{
  "vehicle_id": 1,
  "workshop": "ورشة النور",
  "opened_at": "2026-10-30T14:30:00",
  "opened_on": "2026-10-30",
  "odometer": 89000,
  "puts_in_maintenance": true,
  "next_service_on": "2027-04-30",
  "next_service_odometer": null,
  "force_after_resolution": false,
  "labor_cost": 0,
  "notes": null,
  "lines": [
    {
      "description": "زيت موتور",
      "part_source": "stock",
      "inventory_item_id": 1,
      "quantity": 4,
      "unit_price": 200,
      "from_petty_cash": false
    },
    {
      "description": "قطعة مشتراة",
      "part_source": "purchase",
      "quantity": 1,
      "unit_price": 850,
      "from_petty_cash": true,
      "petty_cash_employee_id": 2,
      "petty_cash_amount": 850
    }
  ]
}
```

### المخزون
| Method | Path |
|--------|------|
| GET | `/inventory` | أصناف + `remaining` + `is_low` |
| GET | `/inventory/catalogs` | قوائم اختيار: `categories` · `units` (افتراضيات + المستخدمة) |
| POST | `/inventory/items` | صنف (+ كمية/سعر وحدة افتتاحي اختياري) |
| PUT | `/inventory/items/{id}` | تعديل صنف (اسم · تصنيف · وحدة · حد تنبيه) |
| POST | `/inventory/batches` | دفعة استلام / زيادة كمية |

**Batch:** `inventory_item_id`, `received_on`, `quantity`, `unit_cost` (**مطلوب ≥ ١**)، اختياري `supplier`, `payment_method`, `from_petty_cash`, `reference`, `notes`

---

## ١٣) المخالفات (متابعة تشغيلية)

| Method | Path |
|--------|------|
| GET | `/violations` | قائمة مع علاقات + `created_by_name` · `confirmed_by_name` · `confirmed_at` · `photo_paths` (لتفاصيل الشيت) |
| POST | `/violations` | تسجيل مع إسناد حيازة تلقائي إن أمكن |
| PUT | `/violations/{id}` | تعديل (تاريخ · عقد · مبلغ · مكان · حالة · مرفق) — مرفوض إن `confirmed`/`paid` |
| POST | `/violations/{id}/confirm` | تأكيد سداد دون قيد |
| POST | `/violations/share` | تجهيز نص واتساب + رابط بيان موقّع (`share_url` · `message_text`) — صلاحية `violations.view` |
| GET | `/public/violations/share` | صفحة HTML عامة (توقيع مؤقت · بلا لوجين) |
| GET | `/public/media/{id}/file` | بث ميديا عام (توقيع مؤقت · بلا لوجين) |
| GET | `/violation-inquiries` | قائمة استعلام اللوحات · `meta.auto_daily_reset` |
| POST | `/violation-inquiries/{vehicle}/mark` | تعليم تم الاستعلام |
| POST | `/violation-inquiries/reset-all` | إعادة كل اللوحات لبانتظار الاستعلام (يمسح العلامات) |

```json
{
  "vehicle_id": 1,
  "occurred_at": "2026-10-20T12:00:00",
  "location": "القاهرة",
  "amount": 200,
  "notes": null,
  "contract_id": null,
  "photo_paths": ["/media/11/file", "/media/12/file"]
}
```

`photo_paths` اختياري · حتى **١٢** مساراً (صورة أو فيديو لكل مسار عبر `POST /media` · ≤ ٤٠٠ ميجا للملف). أول مسار يُنسخ أيضاً إلى `photo_path`.

---

## ١٤) الوسائط (صور وفيديو)

رفع محلي على قرص `local` الخاص (`storage/app/private`) — مناسب لـ cPanel · بلا S3/CDN خارجي افتراضياً.

| Method | Path | الوصف |
|--------|------|--------|
| POST | `/media` | رفع ملف (`multipart/form-data`) |
| GET | `/media/{id}` | بيانات الملف |
| GET | `/media/{id}/file` | بث الملف (مصادق · inline) |
| GET | `/public/media/{id}/file` | بث ملف عبر توقيع مؤقت (واتساب/عميل · بلا لوجين) |
| DELETE | `/media/{id}` | حذف ناعم + إزالة من التخزين |

**POST حقول**
- `file` (مطلوب) — صورة: jpeg/png/webp/gif/heic ≤ **٤٠٠ ميجا** · فيديو: mp4/webm/mov ≤ **٤٠٠ ميجا** · PDF ≤ ٤٠ ميجا (`GET /media/limits` يعيد الحدود الحية)
- `collection` — مثل `customers_id` · `vehicle_docs` · `vehicle_photos` · `inspection_damage` · `general`
- `purpose` — `national_id` · `license` · `document` · `damage` · `primary` · `photo` · …
- `attachable_type` — `customer` · `vehicle` · `contract` · `inspection`
- `attachable_id` — رقم الكيان (اختياري)

عند **إضافة/تعديل عربية**: يُقبل `photo_media_ids` (مصفوفة حتى ١٢ معرّف ميديا) لربط صور المعرض؛ الأولى `purpose=primary` والباقي `photo`. الصور المرفوعة قبل الحفظ بلا `attachable` تُربط عند الإنشاء.

**استجابة مختصرة**
```json
{
  "data": {
    "id": 1,
    "kind": "image",
    "mime_type": "image/jpeg",
    "path": "media/customers_id/….jpg",
    "url": "https://…/api/media/1/file",
    "collection": "customers_id",
    "purpose": "national_id"
  },
  "message": "تم رفع الملف."
}
```

صور الهوية (`purpose` = national_id/license أو `collection` = customers_id) تتطلب صلاحية عرض عملاء / حسّاس.

---

## ١٥) الإشعارات

### `GET /attention`
عدّادات خفيفة لنقاط الانتباه في القائمة وتبويبات الصفحات. بلا أثر جانبي (لا استحقاق جماعي للملاك).

| الحقل | المعنى | النقطة |
|--------|--------|--------|
| `overdue_returns` | عقود نشطة تجاوزت `planned_ends_at` | العقود · حرج |
| `pending_approvals` | عقود `pending` | العقود · حرج |
| `returning_today` / `pickups_today` | راجعة اليوم / تسليم اليوم | تبويب العقود |
| `open_work_orders` | أوامر شغل `open` أو `in_progress` | الصيانة · حرج |
| `blocking_work_orders` | أوامر توقف السيارة | ضمن الصيانة |
| `low_stock` | أصناف رصيدها ≤ حد إعادة الطلب | المخزون · تحذير |
| `open_violations` | مخالفات ليست `paid` ولا `confirmed` | المخالفات · تحذير |
| `unread_notifications` | إشعارات المستخدم الحالي بلا `read_at` | الإشعارات |
| `pending_hr_acks` | إسناد `pending_ack` | الموارد البشرية · حرج |
| `draft_payroll_runs` | مسيرات `draft` | الموارد البشرية · تحذير |
| `blacklisted_customers` | عملاء `blacklist` | العملاء · تحذير |
| `owners_unpaid` | ملاك استحقاقهم المسجّل أكبر من مجموع الصرف | الملاك · تحذير |

العهدة والمصروفات وإخطار القسم بلا طابور معلّق في البيانات، فلا نقطة لها.

### Notifications
| Method | Path |
|--------|------|
| GET | `/notifications` | آخر ٥٠ + `unread` |
| GET | `/notifications/unread-count` | `{ "unread": N }` |
| POST | `/notifications/{id}/read` | تعليم مقروء (مالك الإشعار فقط — حماية IDOR) |

إشعار فوري داخل النظام (وWeb Push إن وُجدت المفاتيح) لكل سوبر أدمن نشط، ما عدا المنفّذ: إضافة أو تعديل عهدة من غير السوبر أدمن (`link_type=petty_cash`) · صرف صيانة بمبلغ (`link_type=maintenance` و`link_id` = العربية). النص يحمل التفاصيل: المنفّذ · صاحب العهدة أو العربية · المبلغ · الرصيد · البنود.

الماسح `php artisan notifications:scan` يشتغل كل ساعة من `schedule:run` (Cron على cPanel). يرسل الإشعار الأول عند تحقق الشرط ثم تذكيراً كل ٢٤ ساعة لنفس السجل ونفس القاعدة، مع **توزيع على نافذة ١٣:٠٠→٠١:٠٠** (١٢ شريحة) حتى لا تتجمّع كل التنبيهات في دقيقة واحدة. خارج النافذة لا إرسال. يشمل: بداية حجز معلّق/معتمد أو نهاية عقد نشط قبلها بيومين، ومتبقي العقد من الدفتر الحي مع `balance_due_on` (قبل الموعد بيومين ثم يومياً بعد فواته حتى السداد)، وباقي المستحقات المالية (تأمين، مالك، راتب معتمد، مخالفة)، ونقص المخزون، والمستندات، والصيانة. Web Push يُرسل مع نفس الصف إن وُجد VAPID.

### Web Push (موبايل)
صلاحية `notifications.view` · يحتاج VAPID في `.env` (`php artisan push:vapid --write`) وHTTPS. `VAPID_SUBJECT` لازم يكون `https://` لنفس الموقع؛ عنوان `mailto` على نطاق غير عام (مثل `.local`) يرفضه آيفون بـ 403.

| Method | Path | الوصف |
|--------|------|--------|
| GET | `/push/vapid-public-key` | المفتاح العام للمتصفح |
| GET | `/push/status` | `{ enabled, devices, app_env, allow_test }` — `allow_test` يكون `false` عندما `APP_ENV=production` |
| POST | `/push/subscribe` | تسجيل جهاز `{ endpoint, keys:{p256dh,auth} }` |
| POST | `/push/unsubscribe` | إلغاء جهاز |
| POST | `/push/test` | إرسال إشعار تجريبي خارج الإنتاج فقط (`403` في `production`). المتصفح لازم يتفعّل من الصفحة أولاً (ترميز aes128gcm). من غير جهاز مشترك يرجع 422 برسالة تطلب التفعيل، ومن غير مفاتيح VAPID رسالة منفصلة. |

---

## ١٦) خريطة الوحدات ↔ المسارات

| وحدة RSD | مسارات API | واجهة PWA |
|----------|------------|-----------|
| أسطول | `/vehicles*` | `/vehicles` |
| عقود | `/contracts*` | `/bookings` |
| تقويم | عبر contracts | `/calendar` |
| معرض | `/showroom` | `/showroom` |
| QR | `/qr` · `/public/vehicles/{id}/qr-card` | `/qr/vehicles/{id}` (تفاصيل إن مسجّل · بطاقة زائر إن لا) |
| فحص/توقيع | handover/return | Bookings sheet |
| وديعة | `/contracts/.../deposit*` | Bookings |
| عملاء/سوداء | `/customers` | `/customers` |
| مخالفات | `/violations` · `/violation-inquiries` | `/violations` · `/violation-inquiries` |
| صيانة | `/work-orders` | `/maintenance` |
| مخزون | `/inventory*` | `/inventory` |
| عهدة | `/petty-cash*` | `/petty-cash` |
| حسابات | `/accounting*` | `/accounts` |
| تقارير | `/reports/summary` | `/reports` |
| موظفون/صلاحيات | `/staff` `/roles` `/employees` | `/staff` · `/staff/:id` |
| إخطار قسم | `/department-notice` | `/department-notice` |
| إعدادات | `/settings/tenant` | `/settings` |
| مُدمج | نفس settings + flags | `/integrator` |
| سجل | `/audit-logs` | `/audit-logs` |
| إشعارات | `/notifications*` · `/push*` | `/notifications` (قائمة + تفعيل Push) |
| وسائط | `/media*` | رفع في العملاء/المركبات/الأضرار |
| ملاك العربيات | `/owners*` | `/owners` |

---

## ١٦‑ب) ملاك العربيات (عربيات الغير)

بعض العربيات ليست ملك الشركة — تُربط بمالك وتُستحق له مبلغ شهري ثابت عند إضافة/تعديل المركبة. يمكن صرف جزء من المستحق في أي يوم، مع رصيد: مستحق · مصروف · متبقي.

| Method | Path | صلاحية |
|--------|------|--------|
| GET | `/owners` | `owners.view` |
| POST | `/owners` | `owners.create` |
| GET | `/owners/{id}` | `owners.view` — عربيات + استحقاقات + سحوبات + رصيد · كل عربية تتضمن `primary_photo_url` · كروت الملف: `vehicles_monthly_total` · `completed_remaining` = max(0, current_month_due + overdue − current_month_withdrawn) · `current_month_withdrawn` · `overdue` · سجل الصرف يعيد `paid_on` (تاريخ محاسبي لنهاية شهر التسوية) و`actual_paid_on` (يوم الصرف الفعلي) |
| PUT | `/owners/{id}` | `owners.update` |
| DELETE | `/owners/{id}` | `owners.delete` — حذف ناعم · يرفض لو فيه عربيات مربوطة أو مستحقات متأخرة (اقفل المستحقات واحذف العربيات أولاً) |
| GET | `/owners/{id}/balance?month=YYYY-MM` | `owners.view` — قراءة فقط، بلا ترحيل · `completed_remaining` = الشهر الحالي + المتأخر − سحب الشهر الحالي |
| POST | `/owners/{id}/accruals` | `owners.accrue` أو `owners.payout` — `{ "through": "YYYY-MM" }` اختياري. Idempotent. شهر مقفل = 422 بلا كتابة. المبلغ = أيام مدنية شاملة في الشهر ÷ أيام ذلك الشهر × الشهري؛ الشهر الكامل = الشهري تماماً. لا شهر جارٍ. لا إعادة كتابة لمستحق قائم |
| POST | `/owners/{id}/payouts` | `owners.payout` (حسّاسة) |
| DELETE | `/owners/{id}/payouts/{payout}` | `owners.payout` — soft-delete + عكس قيد اليومية؛ يعيد الرصيد/المتأخر كما قبل الصرف. شهر مقفل = 422 |
| GET | `/owner-payouts` | `owners.view` |

**على المركبة:** `owner_id` · `owner_monthly_amount` · `owner_since` · حقول مدة عقد الاعتماد (`owner_agreement_*`)

**عقد الاعتماد (custody agreement)** — بين الشركة ومالك العربية عند اعتماد السيارة للتأجير (مستقل عن عقود العملاء):

| Method | Path | صلاحية |
|--------|------|--------|
| GET | `/vehicles/{id}/custody-agreements` | `vehicles.view` |
| POST | `/vehicles/{id}/custody-agreements` | `vehicles.update` — يصدر نسخة ثابتة من القالب النشط `custody_agreement` بعد ملء بيانات الشركة/المالك/العربية/المدة |
| GET | `/vehicles/{id}/custody-agreements/{aid}` | `vehicles.view` |
| GET | `/vehicles/{id}/custody-agreements/{aid}/print` | `vehicles.view` — يعيد `html` المجمد عند الإصدار |

`POST` يقبل اختيارياً `number` · `starts_on` · `ends_on` · `monthly_amount`؛ إن غابت تُؤخذ من حقول `owner_agreement_*` / `owner_monthly_amount` على العربية. تعديل قالب الإعدادات لاحقاً لا يغيّر النسخ الصادرة.

**حقول المالك (عند الإنشاء):** اسم (مطلوب) · هاتف (مطلوب) · هاتف بديل · جنسية (مطلوب، قائمة موحّدة) · رقم قومي/هوية (مطلوب) · بطاقة وش (مطلوب) · بطاقة ضهر (مطلوب) · ملاحظات. **بلا رخصة على المالك** — رخصة التسيير على العربية (`vehicle_documents.document_number` + وش/ضهر + انتهاء).

**ترحيل محاسبي**
- صرف تشغيلي للمالك: مدين `5200` مصروف إيجار ملاك · دائن صندوق `1000` أو بنك `1100` (بدون سقف متبقي)
- حذف الصرف: soft-delete للصف + soft-delete لقيد `owner_payout:{id}` (تحرير `source`) فيعيد النقدية والمصروف والمتأخر

**POST /owners/{id}/payouts**
```json
{ "amount": 3000, "paid_on": "2026-10-15", "payment_method": "cash", "vehicle_id": 12, "notes": "دفعة جزئية" }
```
فتح الملف أو أي GET لا ينشئ استحقاقاً ولا قيد يومية.

`per_page` على القوائم المرقّمة: عدد صحيح من ١ إلى ٢٠٠. صفر أو سالب أو غير رقمي أو أكبر من ٢٠٠ = 422. `page` أقل من ١ أو غير رقمي = 422.

---

## ١٧) أخطاء بيزنس شائعة (`422`)

| رسالة (مثال) | السبب |
|---------------|--------|
| السيارة محجوزة بعقد متعارض | Overlap |
| العميل في القائمة السوداء | status blacklist |
| توقيع العميل على الشاشة إلزامي | فحص |
| عداد الخروج أقل من عداد السيارة | تسليم |
| عداد العودة أقل من عداد الخروج | استلام |
| رصيد العهدة غير كافٍ | spend |
| وضع المعرض غير مفعّل | feature flag |

---

## ١٨) بيانات تجريبية

```
POST /login
email: admin@rpm.local
password: password
```
يُزرع عبر `php artisan db:seed` (`DemoSeeder`).

---

*نهاية وثائق API — الإصدار ١٫١ — يُحدَّث مع أي مسار جديد في نفس الـ PR*

---

## ١٩) إضافات إغلاق الفجوات (٢٫٠)

| Method | Path | صلاحية / ملاحظة |
|--------|------|------------------|
| PUT | `/settings/operational` | `settings.update` — تشغيل يومي فقط |
| PUT | `/integrator/tenant` | دور `super_admin` فقط |
| GET/POST/PUT | `/expenses` · `/expenses/{id}` | `expenses.view` / `create` / `update` — صيانة ↔ `work_order_id` · عهدة `from_petty_cash`+`employee_id` · `GET` يعيد `summary` = كروت العهدة (`total_topup`/`total_spent`/`balance`) + `list_spent`/`count` لمجموع القائمة المفلترة + `employee_name`/`is_aggregated` لتوضيح تبع مين |
| GET/POST | `/payroll` · `/payroll/draft` · `/payroll/{id}/approve` | `hr.salaries` / `hr.payroll_approve` |
| GET/POST/DELETE | `/salary-advances` · `/salary-advances/{id}` | `hr.advances` — سلف الشهر تُخصم من المسودة |
| POST | `/payroll/lines/{id}/payout` | صرف جزئي أو كامل بعد الاعتماد؛ المتبقي يُرحَّل |
| GET/POST | `/employee-assignments` · `…/acknowledge` | `hr.custody` — تأكيد استلام الأدمن |
| GET | `/vehicles/recommend` | العربيات المتاحة في الفترة `from`+`to` (بلا أوزان/درجات) · نافذة ناقصة تُعامل كمتاح الآن فقط · العقد النشط المتأخر بلا استلام يُستبعد إذا بدأت الفترة اليوم · كل صف يتضمن `primary_photo_url` |
| GET/POST | `/vehicles/{id}/tires|batteries|downtime|consumables` | أصول المركبة ٦٫٩–٦٫١١ · ١٤٫١ |
| GET/POST | `/vehicles/{id}/custody-agreements` · `…/{aid}/print` | عقد اعتماد مالك↔شركة · نسخة ثابتة قابلة للطباعة |
| GET/POST | `/document-templates` · `/document-templates/preview` | قوالب العقد · إيصال الاستلام · **عقد الاعتماد** (`custody_agreement`) |
| GET/POST | `/consumable-templates` | قوالب قطع استهلاكية |
| ~~GET/POST `/evaluations`~~ | **موقوف** — لا مسارات؛ التقييمات خارج التشغيل |
| GET/POST | `/chat` | خلف `feature:chat` · حد 100/يوم |
| POST | `/ocr/review` | مراجعة حقول داخلية بلا إرسال خارجي |
| POST | `/print-snapshots` | حفظ نسخة وقت الطباعة |
| GET | `/vehicles/{id}/estimated-odometer` | عداد تقديري أثناء التأجير |

كل المسارات الحساسة محمية بـ `permission:` و/أو `feature:` و/أو `integrator`.

صلاحيات HR الدقيقة: `hr.salaries` · `hr.custody` · `hr.advances` · `hr.expenses` (حساسة حيث ينطبق).
