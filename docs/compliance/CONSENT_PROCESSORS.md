# Processor wording for the portal's notices (Arabic and English)

| | |
|---|---|
| Purpose | One agreed wording, in both languages, that names who processes a user's slide, for (A) the upload acknowledgement, (B) the clinical-use acknowledgement, and (C) the "how your slide is processed" notice linked from both |
| Source of truth for the facts | EGRESS_POLICY.md (flows F1, F2, F3, F5, F6). If a processor or a flow changes, both files change and every notice gets a new version |
| Written | 16 Dec 2026. **Legal review: TBD (lawyer).** Wording is research-not-clinical throughout |

## Processors named

| Processor | What it does with the slide | Named as |
|---|---|---|
| HCMA main server (operated by HCMA AI) | Receives the de-identified slide from the portal, cuts it into images, runs the analysis pipeline (Model C), keeps the analysis record | EN "the HCMA main server" / AR "الخادم الرئيسي لـ HCMA" |
| Anthropic, PBC | Its Claude model reads images of the slide and returns the regions and findings | EN "an external AI provider, Anthropic (Claude)" / AR "مزوّد ذكاء اصطناعي خارجي هو Anthropic (Claude)" |

Not named, because they do not receive portal data today: Google Drive (the backup keeps portal data on the server:
EGRESS_POLICY.md F9 as proposed), RunPod (research jobs only, F11). If management approves
`PORTAL_DATA_TO_CLOUD`, add "Google (encrypted backup storage)" and issue new versions of A, B and C.

## Rules for every text below

- Say "research and demonstration use only, not clinical". Never "diagnosis", "screening" or "clinical decision support" as
  a description of what the system does for the user.
- Name both processors in every notice that leads to analysis. The product name "Model C" may appear, but never instead of
  naming Anthropic.
- Promise only what the code does today: no age, sex, race, notes, name or file name is sent (EGRESS_POLICY.md F1, F5).
  Do **not** write "never used to train AI models" or give Anthropic's retention period until the account question in
  EGRESS_POLICY.md §6 item 2 is settled; text C has a placeholder for it.
- Each language version is its own notice: the receipt stores the version, locale, exact text and its SHA-256 (as
  `UploadAcknowledgement` and `ClinicalAcknowledgement` already do). Changing one character is a new version.
- Show the text in the language of the interface (Task 15); store the locale the user saw.

## A. Upload acknowledgement (checkbox before upload)

Version `2026-12-16.v2`, purpose `upload_research_no_phi`. The English text is the one in code on branch `nasr/p0fix`
(commit a0ab6e1, `backend/app/Runtime/Upload/UploadAcknowledgement.php`). The Arabic text is its translation, to be added
as locale `ar` of the same version.

**English (`en`)**

> I confirm this slide is for research and demonstration use only, not for clinical diagnosis or patient care, and that it does not contain patient-identifying information. I understand that, to analyse it, the de-identified slide is processed by the HCMA main server and by an external AI provider, Anthropic (Claude).

**العربية (`ar`)**

> أؤكد أن هذه الشريحة مخصّصة للبحث والعرض التوضيحي فقط، وليست للتشخيص السريري أو لرعاية المرضى، وأنها لا تحتوي على أي معلومات تكشف هوية المريض. وأفهم أنه لتحليلها تُعالَج الشريحة بعد نزع الهوية على الخادم الرئيسي لـ HCMA ولدى مزوّد ذكاء اصطناعي خارجي هو Anthropic (Claude).

Link under the checkbox: EN "How your slide is processed" / AR "كيف تُعالَج شريحتك" → text C.

## B. Clinical-use acknowledgement (Task 10, before the first result or analysis)

Version `2026-12-16.v1`, purpose `clinical_use_warning`. The English text is the one in code on branch `nasr/review`
(commit 72bcc68, `backend/app/Runtime/Clinical/ClinicalAcknowledgement.php`). Arabic as locale `ar` of the same version.

**English (`en`)**

> Research use only, not clinical. HCMA AI results are research outputs, not a diagnosis. They must not be used for patient care, treatment or any other clinical decision, and every result must be reviewed by a qualified pathologist. Slides you submit for analysis are processed by the HCMA main server and by the external AI provider Anthropic (Claude).

**العربية (`ar`)**

> للاستخدام البحثي فقط، وليس للاستخدام السريري. نتائج HCMA AI مخرجات بحثية وليست تشخيصاً. لا يجوز استخدامها في رعاية المرضى أو علاجهم أو في أي قرار سريري آخر، ويجب أن يراجع كلَّ نتيجة طبيبٌ مختص في علم الأمراض. الشرائح التي ترسلها للتحليل تُعالَج على الخادم الرئيسي لـ HCMA ولدى مزوّد الذكاء الاصطناعي الخارجي Anthropic (Claude).

Button: EN "I understand" / AR "فهمت وأوافق". The receipt records the user's id and name at the time, time, version,
locale, text and SHA-256.

## C. How your slide is processed (notice page linked from A and B)

Version `2026-12-16.n1` (proposed). Placeholders in `[brackets]` are filled by management and the lawyer before
publishing; until then this page is a draft.

**English**

> **How your slide is processed**
>
> HCMA AI provides this service for research and demonstration only. It does not provide a diagnosis and must not be used for patient care.
>
> **What leaves the portal.** When you start an analysis, the portal sends a copy of your slide to the HCMA main server. Before that, the portal removes the slide's label and overview photographs and the text fields in the file (such as the scanner user, date and original file name), and gives the copy a random reference. The portal does not send your name, your email, the file name, or any patient details such as age, sex, race or notes. Text or marks that are part of the tissue image itself cannot be removed, so do not upload a slide that shows a patient's identity anywhere in the image.
>
> **Who processes it.**
> - **The HCMA main server**, operated by HCMA AI, cuts the slide into images and runs the analysis pipeline (Model C).
> - **Anthropic (Claude)**, an external AI provider, receives images of parts of your slide and the organ and stain, and returns the regions and written findings. Anthropic processes data in [country/countries].
>
> **Why.** Only to produce the research analysis you asked for.
>
> **How long it is kept.** The portal keeps your upload and its result for [period]. The HCMA main server keeps the analysis record and the images it read for [period]. Anthropic keeps the data it received for [period under the account terms in force].
>
> **Your choices.** You can remove an upload from "My uploads". To ask what we hold about you, or to have it deleted, write to [privacy contact]. [Legal basis and rights under the applicable law, as approved by the lawyer.]
>
> If any of this changes, we will show you a new version of this notice and ask you to accept it again.

**العربية**

> **كيف تُعالَج شريحتك**
>
> تقدّم HCMA AI هذه الخدمة لأغراض البحث والعرض التوضيحي فقط. وهي لا تقدّم تشخيصاً، ولا يجوز استخدامها في رعاية المرضى.
>
> **ما الذي يخرج من البوابة.** عندما تبدأ التحليل، ترسل البوابة نسخة من شريحتك إلى الخادم الرئيسي لـ HCMA. وقبل ذلك تحذف البوابة من النسخة صورتي الملصق والنظرة العامة، والحقول النصية في الملف (مثل مستخدم الماسح والتاريخ واسم الملف الأصلي)، وتعطيها مرجعاً عشوائياً. ولا ترسل البوابة اسمك ولا بريدك الإلكتروني ولا اسم الملف ولا أي بيانات عن المريض مثل العمر أو الجنس أو العِرق أو الملاحظات. أما النص أو العلامات التي تكون جزءاً من صورة النسيج نفسها فلا يمكن حذفها، لذا لا ترفع شريحة تظهر فيها هوية مريض في أي جزء من الصورة.
>
> **من يعالجها.**
> - **الخادم الرئيسي لـ HCMA**، وتشغّله HCMA AI، يقسّم الشريحة إلى صور ويشغّل مسار التحليل (Model C).
> - **Anthropic (Claude)**، وهو مزوّد ذكاء اصطناعي خارجي، يتلقّى صوراً لأجزاء من شريحتك مع اسم العضو ونوع الصبغة، ويعيد المناطق والملاحظات المكتوبة. وتعالج Anthropic البيانات في [الدولة أو الدول].
>
> **لماذا.** لإعداد التحليل البحثي الذي طلبته فقط.
>
> **مدة الاحتفاظ.** تحتفظ البوابة بالشريحة المرفوعة ونتيجتها مدة [المدة]. ويحتفظ الخادم الرئيسي لـ HCMA بسجل التحليل والصور التي قرأها مدة [المدة]. وتحتفظ Anthropic بالبيانات التي تلقّتها مدة [المدة وفق شروط الحساب السارية].
>
> **خياراتك.** يمكنك إزالة شريحة مرفوعة من صفحة «ملفاتي المرفوعة». ولتعرف ما نحتفظ به عنك أو لتطلب حذفه، راسلنا على [عنوان التواصل للخصوصية]. [الأساس النظامي والحقوق وفق النظام المعمول به، كما يعتمدها المحامي.]
>
> إذا تغيّر أي مما سبق، سنعرض عليك نسخة جديدة من هذا الإشعار ونطلب موافقتك عليها من جديد.

## Implementation notes for the portal

| Item | Where | State |
|---|---|---|
| A, English, v2 | `UploadAcknowledgement::TEXT`, `TEXTS['2026-12-16.v2']` | Done on `nasr/p0fix` (a0ab6e1) |
| A, Arabic | Add an `ar` text for `2026-12-16.v2` and store the shown locale; today `LOCALE` is the constant `en` | Task 15 |
| B, English, v1 | `ClinicalAcknowledgement::TEXT` | Done on `nasr/review` (72bcc68) |
| B, Arabic | Same as A, Arabic | Task 15 |
| C | A public page linked from both checkboxes; publish only after the placeholders are filled and approved | Management / lawyer |
| Old receipts | Receipts for `2026-12-12.v1` stay valid evidence of what they said; they do not cover analysis by Anthropic. An upload with only a v1 receipt must be re-acknowledged before analysis (`nasr/p0fix` does this) | Done |
| Test | A test that fails if the notices stop naming "Anthropic" or start promising "not used for training" before §6 item 2 of EGRESS_POLICY.md is settled | Proposed for Task 15 |
