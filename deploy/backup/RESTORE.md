# دليل استرجاع السيرفر من النسخة الاحتياطية المشفّرة

النسخة الاحتياطية اليومية للسيرفر محفوظة على جوجل درايف **مشفّرة** في المجلد `HISTO_SERVER_BACKUP_ENC`. يُحدَّث كل يوم في الساعة 01:30 بتوقيت غرينتش، ولا يُرفع فيه إلا ما تغيّر منذ اليوم السابق. إذا كان السيرفر متوقفاً في ذلك الوقت، تعمل النسخة تلقائياً فور عودته.

> تنبيه: محتوى الملفات وأسماؤها مشفّرة على السيرفر قبل رفعها، فما تراه على درايف أسماء غير مفهومة. لقراءتها تحتاج **كلمتي سر التشفير** (password و password2) المحفوظتين لدى المالك خارج السيرفر وخارج درايف. من دونهما لا يمكن استرجاع أي شيء.

## ما ليس في هذه النسخة

| ما لا يُرفع | السبب | كيف يُستعاد |
|---|---|---|
| ملفات `.env` ومفاتيح SSH الخاصة ومفاتيح TLS الخاصة وتسجيل دخول درايف وتسجيل دخول Claude وسجلات الأوامر | بيانات دخول؛ النسخة لا تكون مكاناً ثانياً يعمل منه مفتاح مسروق | تُنشأ من جديد: الخطوة 6 |
| كلمات سر حسابات MySQL | الصلاحيات تُرفع بدونها (`_grants`) | يُنشأ كل حساب بكلمة سر جديدة: الخطوة 4 |
| بيانات بوابة العرض (قاعدة `histopathology_demo`، الشرائح المرفوعة ونتائجها، سجلاتها، وتشخيصات V2 ومحادثات Claude لتحليلات البوابة) | البوابة تعد مستخدميها ألا يخرج شيء دون موافقة؛ لم تُعتمد وجهة سحابية لها بعد | نسخ قاعدة البوابة اليومية على السيرفر نفسه في `/var/backups/histo-backup`؛ ونسخة يسحبها المالك إلى جهاز للشركة (RUNBOOK.md، الخطوة 7) |

## ماذا يوجد في كل مجلد (بعد فك التشفير)

| المجلد | محتواه |
|---|---|
| `current/` | أحدث نسخة من كل جزء من البيانات، كل جزء في ملف مضغوط واحد |
| `history/<التاريخ>/` | النسخ القديمة التي استُبدلت في ذلك اليوم، تُحفظ 90 يوماً |
| `snapshots/databases/` | نسخ مؤرخة من قواعد البيانات: كل نسخة خلال آخر 45 يوماً، ثم نسخة من كل شهر بلا حذف |
| `snapshots/databases/_grants/` | صلاحيات حسابات MySQL بدون كلمات السر |
| `snapshots/system/` | نسخ مؤرخة من إعدادات السيرفر بالطريقة نفسها |
| `drive-copies/training/` | نسخة من رؤوس كلام المدرّبة التي يرفعها سيرفر التدريب إلى درايف |
| `status/last-run.json` | نتيجة آخر نسخة: متى تمت، وما الذي رُفع، وما بقي على السيرفر، وكم ملف دخول حُجب |
| `status/manifest.json` | قائمة بكل ملف ومكان استرجاعه على السيرفر وبصمته |
| `status/restore-test.json` | نتيجة آخر اختبار استرجاع أسبوعي |
| `logs/` | سجلّ كل يوم |

## الأجزاء ومكان استرجاع كل منها

| الملف داخل مجلد `current/` | ما هو | يُسترجع إلى |
|---|---|---|
| `app/code` | كود الموقع (بدون `.env`) | `/var/www/html/histopathology-ai-management` |
| `app/storage` | ملفات الموقع المرفوعة والأدلة والصور المصغرة (بدون تسجيل دخول درايف) | `/var/www/html/histopathology-ai-management/storage` |
| `app/logs` | سجلات الموقع | `/var/www/html/histopathology-ai-management/storage/logs` |
| `app/v2_diagnose/<رقم>` | كل تشخيص أجراه النظام بنتائجه وصوره، عدا تحليلات البوابة | `/var/www/html/histopathology-ai-management/storage/app/v2_diagnose` |
| `models/histo-idc-ilc` | رأس الانحدار اللوجستي المنشور مع أدوات التنبؤ والتقييم | `/opt/histo-idc-ilc` |
| `research/HISTO_AI/<مجلد>` | مجلدات البحث والتجارب | `/var/www/HISTO_AI` |
| `claude/home` | إعدادات Claude الذي يشغّل التشخيص (بدون تسجيل الدخول) | `/var/lib/histo-claude` |
| `claude/projects/<مجلد>` | المحادثة الكاملة لكل جلسة تشخيص، عدا تحليلات البوابة | `/var/lib/histo-claude/.claude/projects` |
| `codex/sessions/<سنة>/<شهر>/<يوم>` | السجل الكامل لكل قراءة في التشخيص 3، ملف لكل يوم | `/var/lib/histo-codex/sessions` |
| `demo/code` | كود موقع العرض التجريبي (بدون `.env`) | `/var/www/histopathology-demo` |
| `root/histo_backup_20260812` | نسخة يدوية قديمة من أغسطس | `/root/histo_backup_20260812_221403` |
| `home/histo-rdb` | ملفات سطح المكتب البعيد | `/home/histo-rdb` |

المكان الدقيق لكل ملف مذكور أيضاً في `status/manifest.json` تحت الحقل `base`.

## الاسترجاع خطوة بخطوة على سيرفر جديد

### 1. تجهيز السيرفر

ثبّت الحزم الأساسية (أوبونتو):

```bash
apt-get update
apt-get install -y nginx mysql-server php8.4-fpm php8.4-mysql php8.4-xml php8.4-curl \
    php8.4-mbstring php8.4-zip php8.4-gd php8.4-intl supervisor redis-server rclone zstd python3-venv git
```

القائمة الكاملة لما كان مثبتاً موجودة داخل نسخة النظام في الملف `var/lib/histo-backup/sysinfo/apt-manual.txt`.

### 2. ربط درايف وفك التشفير وتنزيل النسخة

```bash
install -d -m 700 /etc/histo-backup
rclone config        # أنشئ اتصالاً باسم gdrive بحساب جوجل نفسه (نوع drive)
rclone config        # ثم أنشئ اتصالاً باسم histo-crypt من نوع crypt:
                     #   remote = gdrive:HISTO_SERVER_BACKUP_ENC
                     #   filename_encryption = standard، directory_name_encryption = true
                     #   اختر "type in my own password" وأدخل كلمتي السر المحفوظتين لدى المالك
mkdir -p /restore && cd /restore
rclone copy histo-crypt:HISTO_SERVER_BACKUP/current   ./current   -P
rclone copy histo-crypt:HISTO_SERVER_BACKUP/snapshots ./snapshots -P
rclone copy histo-crypt:HISTO_SERVER_BACKUP/status    ./status    -P
```

إذا ظهر الخطأ `failed to authenticate decrypted block` فكلمتا السر غير صحيحتين أو الملف تالف.

### 3. استرجاع إعدادات السيرفر

اختر أحدث ملف في مجلد `snapshots/system/` وافتحه أولاً في مجلد جانبي، ثم انسخ منه ما تحتاجه:

```bash
mkdir -p /restore/system && tar --zstd -xpf snapshots/system/system_<التاريخ>.tar.zst -C /restore/system
cp -a /restore/system/etc/nginx/. /etc/nginx/
cp -a /restore/system/etc/supervisor/. /etc/supervisor/
cp -a /restore/system/etc/systemd/system/. /etc/systemd/system/
systemctl daemon-reload
```

شهادة TLS لا تُسترجع (مفتاحها الخاص غير موجود في النسخة): تُصدر من جديد في الخطوة 6.

### 4. استرجاع قواعد البيانات

```bash
zstd -dc snapshots/databases/histo_training/histo_training_<التاريخ>.sql.zst | mysql
```

وهكذا لكل قاعدة في `snapshots/databases/`. ثم الحسابات: افتح ملف `_grants`، وأنشئ كل حساب مذكور فيه بكلمة سر **جديدة**، ثم شغّل الملف:

```bash
zstd -dc snapshots/databases/_grants/_grants_<التاريخ>.sql.zst | less     # أسماء الحسابات
mysql -e "CREATE USER 'histo'@'localhost' IDENTIFIED BY '<كلمة سر جديدة>';"  # لكل حساب
zstd -dc snapshots/databases/_grants/_grants_<التاريخ>.sql.zst | mysql
```

قاعدة البوابة `histopathology_demo` ليست هنا: إن بقي السيرفر القديم فهي في `/var/backups/histo-backup/databases/`، وإلا فمن النسخة التي يحفظها المالك.

### 5. استرجاع ملفات الموقع والنماذج

كل ملف في `current/` يُفك في مكانه المذكور في الجدول أعلاه. مثال:

```bash
mkdir -p /var/www/html/histopathology-ai-management
tar --zstd -xpf current/app/code.tar.zst    -C /var/www/html/histopathology-ai-management
mkdir -p /var/www/html/histopathology-ai-management/storage
tar --zstd -xpf current/app/storage.tar.zst -C /var/www/html/histopathology-ai-management/storage
mkdir -p /opt/histo-idc-ilc
tar --zstd -xpf current/models/histo-idc-ilc.tar.zst -C /opt/histo-idc-ilc
```

لاسترجاع كل التشخيصات دفعة واحدة:

```bash
D=/var/www/html/histopathology-ai-management/storage/app/v2_diagnose
mkdir -p $D
for f in current/app/v2_diagnose/*.tar.zst; do tar --zstd -xpf "$f" -C $D; done
```

ولاسترجاع سجلات قراءات التشخيص 3 كلها:

```bash
D=/var/lib/histo-codex/sessions
mkdir -p $D
find current/codex/sessions -name '*.tar.zst' -exec tar --zstd -xpf {} -C $D \;
chown -R www-data:www-data /var/lib/histo-codex
```

سجلات يومي 17 و18 ديسمبر 2026 نُقلت يدوياً قبل أن تدخل النسخ اليومي، فهي في مجلد `codex/sessions/2026/12/` على درايف خارج `current/`، ملفات عادية غير مضغوطة ولا مشفرة، ومعها `manifest_17.md5` و`manifest_18.md5` لفحصها. تُنسخ إلى المجلد نفسه بـ `rclone copy`.

### 6. إنشاء بيانات الدخول من جديد

هذه لا تُنسخ أبداً، وتُنشأ جديدة:

1. **ملفا `.env`** للموقع والبوابة: انسخ `.env.example` إلى `.env` واملأه. قيمة `APP_KEY` لكل موقع يحفظها المالك في مدير كلمات السر؛ إن فُقدت فأنشئ واحدة (`php artisan key:generate`)، وعندها يُعاد إدخال كل قيمة مشفّرة في قاعدة البيانات (مثل بيانات اتصال البوابة بالخادم الرئيسي) ويعيد المستخدمون تسجيل الدخول.
2. **كلمات سر قواعد البيانات**: هي الكلمات الجديدة من الخطوة 4.
3. **تسجيل دخول درايف للموقع**: `rclone config` باسم الاتصال نفسه وحفظه في `storage/app/rclone.conf` بملكية `www-data`.
4. **شهادة TLS**: `certbot --nginx -d <النطاق>`.
5. **مفاتيح SSH**: مفاتيح جديدة؛ `authorized_keys` موجود في نسخة النظام.
6. **Claude الذي يشغّل التشخيص**: سجّل الدخول من جديد بالمستخدم الذي يشغّل العامل وبـ `HOME=/var/lib/histo-claude`.
7. **رموز الربط** (`DEMO_PORTAL_TOKEN` ومفتاح RunPod ومفاتيح الخوادم): تُصدر جديدة وتُحدَّث في الطرفين.

### 7. إعادة بناء ما لا يُنسخ

```bash
cd /var/www/html/histopathology-ai-management
composer install --no-dev
python3 -m venv venv && venv/bin/pip install -r /restore/system/var/lib/histo-backup/sysinfo/pip-app-venv.txt
python3 -m venv /opt/histo-venv && /opt/histo-venv/bin/pip install -r /restore/system/var/lib/histo-backup/sysinfo/pip-opt-histo-venv.txt
chown -R www-data:www-data storage bootstrap/cache
systemctl restart php8.4-fpm nginx supervisor
```

الشرائح الأصلية محفوظة أصلاً على درايف في مجلد `samples`، ونسخها المؤقتة على السيرفر يعيد الموقع بناءها عند الحاجة.

### 8. إعادة تشغيل النسخ اليومي

انقل ملف الاتصال المشفّر إلى مكانه ثم ثبّت الأداة:

```bash
rclone config show histo-crypt          # تأكد أنه من نوع crypt
# اكتب القسم [histo-crypt] وحده في /etc/histo-backup/crypt.conf بصلاحية 600
cd /var/www/html/histopathology-ai-management/deploy/backup && bash install.sh
histo-backup-restore-test               # تأكد أن الاسترجاع يعمل
```

## استرجاع ملف واحد أو يوم سابق

```bash
rclone copy "histo-crypt:HISTO_SERVER_BACKUP/history/2026-12-20/app/storage.tar.zst" /tmp/old/
mkdir -p /tmp/old/x && tar --zstd -xpf /tmp/old/storage.tar.zst -C /tmp/old/x
```

## أوامر المتابعة على السيرفر

```bash
systemctl list-timers 'histo-backup*'      # موعد النسخة القادمة واختبار الاسترجاع القادم
journalctl -u histo-backup -n 100          # سجل آخر تشغيل
cat /var/lib/histo-backup/last-run.json     # نتيجة آخر نسخة
cat /var/lib/histo-backup/restore-test.json # نتيجة آخر اختبار استرجاع
systemctl start histo-backup               # تشغيل نسخة الآن يدوياً
histo-backup --dry-run                     # عرض ما سيُرفع دون رفع شيء
histo-backup-restore-test                  # اختبار استرجاع الآن
```
