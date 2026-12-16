# دليل استرجاع السيرفر من النسخة الاحتياطية

هذا المجلد على جوجل درايف هو النسخة الاحتياطية اليومية الكاملة لسيرفر الموقع. يُحدَّث كل يوم في الساعة 01:30 بتوقيت غرينتش، ولا يُرفع فيه إلا ما تغيّر منذ اليوم السابق. إذا كان السيرفر متوقفاً في ذلك الوقت، تعمل النسخة تلقائياً فور عودته.

> تنبيه: هذا المجلد يحتوي على كلمات سر الموقع ومفاتيح الدخول وشهادات الأمان. لا تشاركه مع أي شخص.

## ماذا يوجد في كل مجلد

| المجلد | محتواه |
|---|---|
| `current/` | أحدث نسخة من كل جزء من البيانات، كل جزء في ملف مضغوط واحد |
| `history/<التاريخ>/` | النسخ القديمة التي استُبدلت في ذلك اليوم، تُحفظ 90 يوماً |
| `snapshots/databases/` | نسخ مؤرخة من قواعد البيانات: كل نسخة خلال آخر 45 يوماً، ثم نسخة من كل شهر بلا حذف |
| `snapshots/system/` | نسخ مؤرخة من إعدادات السيرفر بالطريقة نفسها |
| `drive-copies/training/` | نسخة من رؤوس كلام المدرّبة التي يرفعها سيرفر التدريب إلى درايف |
| `status/last-run.json` | نتيجة آخر نسخة: متى تمت، وما الذي رُفع، وهل فشل شيء |
| `status/manifest.json` | قائمة بكل ملف ومكان استرجاعه على السيرفر |
| `logs/` | سجلّ كل يوم |

## الأجزاء ومكان استرجاع كل منها

| الملف داخل مجلد `current/` | ما هو | يُسترجع إلى |
|---|---|---|
| `app/code` | كود الموقع وملف الإعدادات السرية | `/var/www/html/histopathology-ai-management` |
| `app/storage` | ملفات الموقع المرفوعة والأدلة والصور المصغرة | `/var/www/html/histopathology-ai-management/storage` |
| `app/logs` | سجلات الموقع | `/var/www/html/histopathology-ai-management/storage/logs` |
| `app/v2_diagnose/<رقم>` | كل تشخيص أجراه النظام بنتائجه وصوره | `/var/www/html/histopathology-ai-management/storage/app/v2_diagnose` |
| `models/histo-idc-ilc` | رأس الانحدار اللوجستي المنشور مع أدوات التنبؤ والتقييم | `/opt/histo-idc-ilc` |
| `research/HISTO_AI/<مجلد>` | مجلدات البحث والتجارب | `/var/www/HISTO_AI` |
| `claude/home` | حساب كلود الذي يشغّل التشخيص وإعداداته | `/var/lib/histo-claude` |
| `claude/projects/<مجلد>` | المحادثة الكاملة لكل جلسة تشخيص | `/var/lib/histo-claude/.claude/projects` |
| `demo/...` | موقع العرض التجريبي وملفاته | `/var/www/histopathology-demo` |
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

### 2. ربط درايف وتنزيل النسخة

```bash
rclone config          # أنشئ اتصالاً باسم gdrive بحساب جوجل نفسه
mkdir -p /restore && cd /restore
rclone copy gdrive:HISTO_SERVER_BACKUP/current ./current -P
rclone copy gdrive:HISTO_SERVER_BACKUP/snapshots ./snapshots -P
```

### 3. استرجاع إعدادات السيرفر

اختر أحدث ملف في مجلد `snapshots/system/` وافتحه أولاً في مجلد جانبي، ثم انسخ منه ما تحتاجه (إعدادات إنجن إكس، والمشرف، وخدمات النظام، والشهادات):

```bash
mkdir -p /restore/system && tar --zstd -xpf snapshots/system/system_<التاريخ>.tar.zst -C /restore/system
cp -a /restore/system/etc/nginx/. /etc/nginx/
cp -a /restore/system/etc/supervisor/. /etc/supervisor/
cp -a /restore/system/etc/letsencrypt/. /etc/letsencrypt/
cp -a /restore/system/etc/systemd/system/. /etc/systemd/system/
systemctl daemon-reload
```

### 4. استرجاع قواعد البيانات

```bash
zstd -dc snapshots/databases/_users/_users_<التاريخ>.sql.zst | mysql
zstd -dc snapshots/databases/histo_training/histo_training_<التاريخ>.sql.zst | mysql
zstd -dc snapshots/databases/histopathology_demo/histopathology_demo_<التاريخ>.sql.zst | mysql
```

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

### 6. إعادة بناء ما لا يُنسخ

هذه الأجزاء لا تُنسخ لأنها تُبنى من جديد بأمر واحد:

```bash
cd /var/www/html/histopathology-ai-management
composer install --no-dev
python3 -m venv venv && venv/bin/pip install -r /restore/system/var/lib/histo-backup/sysinfo/pip-app-venv.txt
python3 -m venv /opt/histo-venv && /opt/histo-venv/bin/pip install -r /restore/system/var/lib/histo-backup/sysinfo/pip-opt-histo-venv.txt
chown -R www-data:www-data storage bootstrap/cache
systemctl restart php8.4-fpm nginx supervisor
```

الشرائح الأصلية محفوظة أصلاً على درايف في مجلد `samples`، ونسخها المؤقتة على السيرفر يعيد الموقع بناءها عند الحاجة.

### 7. إعادة تشغيل النسخ اليومي

```bash
cd /restore/system/usr/local/lib/histo-backup && bash install.sh
```

أو انسخ مجلد `deploy/backup` من كود الموقع وشغّل منه `install.sh`.

## استرجاع ملف واحد أو يوم سابق

لاسترجاع نسخة قديمة من جزء معيّن، ابحث عنه في `history/<التاريخ>/` بالاسم نفسه، وفكّه في مجلد جانبي ثم انسخ منه ما تحتاج:

```bash
rclone copy "gdrive:HISTO_SERVER_BACKUP/history/2026-12-20/app/storage.tar.zst" /tmp/old/
mkdir -p /tmp/old/x && tar --zstd -xpf /tmp/old/storage.tar.zst -C /tmp/old/x
```

## أوامر المتابعة على السيرفر

```bash
systemctl list-timers histo-backup.timer   # موعد النسخة القادمة
journalctl -u histo-backup -n 100          # سجل آخر تشغيل
cat /var/lib/histo-backup/last-run.json     # نتيجة آخر نسخة
systemctl start histo-backup               # تشغيل نسخة الآن يدوياً
histo-backup --dry-run                     # عرض ما سيُرفع دون رفع شيء
```
