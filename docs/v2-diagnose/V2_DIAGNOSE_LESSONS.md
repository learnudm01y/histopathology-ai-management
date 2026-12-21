# V2 Diagnose — wrong answers, their causes, and what stops them

Every wrong answer that was studied, what the tissue actually showed, why the
model got it wrong, and the change it produced. Read this before changing
`resources/prompts/v2_diagnose.md`, `scripts/v2_tools.py` or the isolation in
`app/Services/V2DiagnoseRunner.php`.

## The rules of the process

1. **Look at the tissue before blaming the model.** Read the regions the model
   based its call on at full resolution from the original slide (40×,
   `openslide read_region` at level 0), and decide whether the archive label or
   the model is wrong. A label can be wrong, and BRACS has no class for lobular
   neoplasia.
2. **A rule is general pathology, never a case.** No slide name, tile id or
   answer goes into the prompt. A rule must also guard against the opposite
   error (a lobular rule must not make every tumour lobular).
3. **A slide a rule was written from is a tuning sample.** Add its sample id to
   `config/v2_diagnose.php` → `tuning_samples`. A correct answer on it after
   the rule is expected, not evidence.
4. **A rule is proved on slides it was not written from.**
   `php artisan v2:evaluate --queue --per-class=5` runs unseen slides blind;
   `php artisan v2:evaluate` scores them. Accuracy is counted per prompt
   version (`prompt_version` in each run folder), held-out apart from tuning.
5. **A voided run is not an answer.** A run failed by the integrity check is
   reported as VOID. Its draft result.json is never counted, however right it
   looks.

## Cases

### Run #25 — BRACS_1408, recorded PB, answered LCIS (0.55)

- **Tissue at 40×:** a lobulocentric nodule of crowded small acini, most with
  **open lumens** holding secretion, cells with abundant clear or vacuolated
  cytoplasm lining the lumens, a flat myoepithelial rim, units not expanded.
  This is adenosis with clear-cell or pseudolactational change, benign as
  recorded.
- **Why wrong:** the model saw it at about 1 µm/px (a 10× objective), where
  vacuolated cells around small lumens merge into "filled acini". It had no
  code for doubt (ALH, SUSP), and no rule stopped a carcinoma-in-situ code at
  low confidence.
- **Changes:** the `zoom` helper (0.5 µm/px crops) and a duty to zoom before
  any in-situ, atypia or lobular call; written criteria for LCIS/ALH,
  DCIS/ADH and invasion; the list of benign mimics to rule out by name; a 0.65
  confidence floor for carcinoma codes, SUSP below it; codes ALH, ADH, FEA,
  SUSP, SA, PAP. (562ba5e)
- **After:** run #32, SA (0.55), correct. Tuning sample, not evidence.

### Run #21 — TCGA-AC-A2FO, recorded ILC, answered IDC (0.80)

- **Tissue at 40×:** single cells and single files in dense collagen, loosely
  cohesive cords of cells with abundant pale or foamy cytoplasm and vesicular
  nuclei with nucleoli, rounded lumen-less nests (alveolar pattern), **no
  tubules anywhere**. This is pleomorphic or histiocytoid ILC with alveolar
  areas, consistent with the label (E-cadherin would confirm).
- **Why wrong:** the model took large, atypical nuclei as evidence against a
  lobular type, and read the alveolar nests as NST nests or vascular invasion.
  It noted "no tubules" and a lobular differential, yet answered IDC at 0.80.
- **Changes:** the type is decided by growth pattern and cohesion, not by
  nuclear size. The prompt lists the ILC variants, the features that point
  each way, MIXED when both are substantial, and that artefactual discohesion
  does not count. (d024924)
- **After:** run #31, ILC (0.70), correct. Tuning sample, not evidence.

### Run #36 — TCGA-E9-A1R4, recorded IDC, answered ILC (0.70), held-out

- **Tissue at 40×:** cohesive cords and trabeculae with **true small lumens
  lined by polarised tumour cells** (tubule formation), next to solid sheets of
  large polygonal cells with distinct borders and plasmacytoid nuclei. This is
  high-grade IDC NST; the solid areas resemble pleomorphic ILC only at a
  glance.
- **Why wrong:** an overcorrection by the #21 rule. The model anchored on the
  solid plasmacytoid sheets, noted "rosette-like lumina" but did not zoom into
  them, and declared "no convincing tubules".
- **Changes:** before ILC, zoom into at least three separate tumour areas
  looking for lumens; true glands make pure ILC unlikely; solid sheets of large
  plasmacytoid cells occur in high-grade IDC and are not lobular on their own.

- **Re-run with the lumen rule: still ILC (0.72).** The model zoomed ten areas
  as told, including P075, but at its top (500, 400); the glands sit at its
  bottom (480, 860). The rule was right, but the model chose where to look,
  and it looked where its first impression pointed.
- **Tried and rejected: an automatic gland-lumen detector** (round empty
  spaces ringed by nuclei). On ILC tiles it found up to 160 "lumens" per tile
  (pale cytoplasm and intracytoplasmic vacuoles), against about 50 on the IDC
  tile, so it would have pushed ILC towards IDC. It was not shipped.
- **Changes:** `survey` — the tool, not the model, picks 12 places, one per
  region of the dense tissue across the whole slide (k-means over density
  cells, the densest cell of each region), and cuts full-resolution crops of
  them. The model must read all of them before settling the diagnosis. The
  pick favours no type.
- **Re-run with survey (d41c5d1): IDC (0.80), correct.** It cited the "focal
  true tubules (P075)" and kept pleomorphic ILC as the differential. The P075
  crop was the model's own zoom, not one of the 12 survey crops, so this run
  does not show that survey itself found the glands. Its session held nothing
  from earlier attempts (a fresh prompt, no project memory, no resume).

### Run #7 — TCGA-GM-A2D9, recorded Normal, answered IDC (0.45), before the rules

- **Tissue at 40×:** a frozen section (TCGA `-TS`), fragmented and crushed,
  with elongated cords of bland oval, streaming nuclei in sclerotic stroma,
  some with small lumens. These are compressed benign ducts, vessels and
  nerves, with no convincing atypia.
- **Why wrong:** crush and freezing artefact read as infiltration, and IDC
  given at 0.45. The calibration floor (0.65 → SUSP) added for #25 already
  forbids this answer.
- **Changes:** a note that cords of bland cells in crushed or frozen tissue
  are usually benign structures and need atypia on zoom.

### Runs #6, #8, #51, #53 — recorded Normal, answered NONDX (partial)

- **Tissue:** every TCGA "Normal" slide is a frozen section of non-tumour
  tissue (`-11A…-TS/BS`). These four hold fat, stroma, vessels, fibrin or
  mounting medium and **no ducts or lobules**. Morphologically, NONDX was
  defensible.
- **Cause:** a definitional mismatch. "Normal" in the archive means
  non-tumour tissue, not breast parenchyma seen. A standard sign-out for such
  tissue is "benign fibroadipose tissue, no epithelium sampled", not
  non-diagnostic.
- **Changes:** NORMAL for non-lesional tissue without epithelium, with a line
  5 note that no epithelium was sampled; NONDX only for tissue too damaged or
  scant to exclude a lesion. **This rule moves answers towards the scoring
  rule: judge it only on held-out normal slides.**
- **Confound to remember:** in this archive, Normal equals frozen section and
  tumour mostly equals FFPE `DX`. Preparation alone separates the classes.

### Run #11 — BRACS_1511, recorded PB, answered NORMAL (partial), before the rules

- **Tissue:** mostly fat; a narrow fibrous band holds a few lobules, one with
  crowded acini and mild hyperplasia, which the model itself flagged. The
  benign lesion is minor, and PB versus normal here is borderline. Tissue
  masking skips most of the fat (pale), which does not affect epithelial
  lesions.
- **Changes:** none. Not used for a rule.

### Technical failures

- **#10, #14 (BRACS_1338, BRACS_1370):** OpenSlide cannot open the files; they
  are truncated on Drive. They need a fresh download from the BRACS source; a
  re-run cannot fix this.
- **#17 (TCGA-OL-A5RY):** the slide declares no scale. Fixed in c0953a2 (scale
  estimated from nuclear size); #27 on the same slide was correct.
- **#48, #50:** voided by the integrity check for a refused command writing to
  `/dev/null`. This was a false positive, fixed in f44543c.

## Brain, lung, prostate batch (runs #56–#115, 2026-10-01)

53 correct, 4 partial and 3 wrong of 60 held-out slides; PRAD 20/20. Studied:

- **#91 LUSC → NSCLC (partial).** The model saw keratin-pearl-like whorls and
  still gave NSCLC. Rule: keratinisation, pearls or intercellular bridges
  make it LUSC; NSCLC only without any differentiation (WHO).
- **#74 LGG → GBM (partial).** Its "necrosis" (P361) is at 20× a cleft with
  degenerating gemistocytic cells, a tear rather than coagulative or
  palisading necrosis, and there is no MVP. Rule: grade 4 needs palisading
  necrosis or definite MVP on zoom; tears and haemorrhage do not count.
- **#62 GBM → PXA (wrong).** Bizarre giant and xanthomatous cells, but the
  model itself saw the tumour infiltrating the brain. Rule: PXA (rare, young)
  only for a circumscribed tumour with eosinophilic granular bodies; an
  infiltrating pleomorphic glioma is giant-cell GBM.
- **#73 LGG → GBM (partial), not changed.** P312 shows genuine glomeruloid
  microvascular proliferation, histologically grade 4. The slide and the
  label disagree; WHO 2021 grading also depends on molecular tests that H&E
  cannot give.
- **#59 GBM → LGG (partial), not changed.** A fragmented biopsy with no
  necrosis or MVP visible; the model said GBM is not excluded. H&E cannot do
  more.
- **#78 LUAD → PSC (wrong → partial by scoring).** At 20× there are fascicles of
  spindle and epithelioid cells with vacuolated cytoplasm, and no glands in the
  zoomed areas: a pleomorphic/sarcomatoid carcinoma, which WHO classifies
  apart from adenocarcinoma even with a glandular component. Scoring now
  counts PSC/PLEO on LUAD or LUSC as a related non-small cell carcinoma.
- **#83 LUAD → PLCH (wrong), label to review.** At 40× the zoomed areas are
  sheets of eosinophils, lymphocytes and histiocytoid cells with anthracotic
  pigment, with no glands or cohesive malignant epithelium. The model
  described the slide accurately. Either this diagnostic slide does not hold
  the tumour, or the tumour is a minor focus. It needs a pathologist's look,
  not a rule.
  - **Follow-up (2026-10-03):** the case record is adenocarcinoma NOS, stage IB,
    peripheral, with a consistent pathology review, so the label is right for
    the case. All 73 tiles plus nine 20× regions across both pieces show
    lymphoid aggregates, eosinophils, fibrosis, histiocytoid cells and native
    bronchioles, with scattered large epithelioid cells that H&E cannot place,
    and no gland, papilla or lepidic growth. The model's error was not the
    description but the leap to a rare entity at 0.55 without stains. Rules:
    inflammation can hide carcinoma (SUSP with keratin/TTF-1), and rare or
    non-neoplastic specific diagnoses need the same 0.65 floor as carcinoma.
    The right answer for this slide is SUSP, which scores partial: the slide
    cannot give more.
  - **Re-run with those rules: LCH (0.68)**, above the floor, with grooved
    nuclei, no nucleoli and eosinophils cited, and keratin/TTF-1 named to
    exclude a carcinoma. The patient was a smoker (heavy anthracosis), and
    pulmonary LCH is a smoking-related lesion that can lie next to a lung
    carcinoma, so this block most likely holds the LCH, not the tumour. The
    model reads the slide, and the label describes the case. The slide is
    listed in `label_review` (config): its runs show "label under review",
    counted neither right nor wrong, until a pathologist settles it. Pushing
    the model towards "adenocarcinoma" here would teach it to answer the
    label, not the tissue.

Technical: #62 read all 16 contact sheets; its "contact sheets failed to
display" remark is not supported by its session (59 images returned, no
error, no compaction). It finished 243 tiles in 4 minutes, and #83 opened 4
tiles in 110 s: thin readings, which survey now partly guards against.

## Re-runs

A re-run keeps its id (`php artisan v2:rerun <ids>`, or Re-run on the page).
The previous attempt's folder stays as `<id>.attemptN`, and its answer is
written into the stage log. #53 and #54 were opened as new runs before this
existed.

## Speed (2026-11-25)

Measured on 4 slides (42–444 tiles), each analysed by several variants of
the instructions, in a harness that used the runner's own CLI flags.

- The model's time is spent generating text (about 100 tokens a second), not
  waiting between steps. Writing result.json took 30–50% of an analysis,
  because `patches` listed every tile as JSON and every region carried a
  polygon. The compact `tiles` form, with the polygon optional, plus batched
  reads cut the analysis from 132–439 s to 82–163 s. Every diagnosis stayed
  correct.
- **Never tell the model the run is timed.** With that sentence it opened
  fewer tiles, and on the 444-tile prostate it marked tumour tiles as normal
  without opening them (Gleason 3+3 against 3+4). The Pace section says that
  batching changes the speed of the reading, never its amount.
- **`--effort low` is rejected.** It skipped views and survey crops and
  called a GBM an LGG.
- **Parallel sheet-reader subagents are rejected.** They were no faster on
  the large slide, because merging their reports cost more than reading.
- **The baseline is not reproducible on large prostate slides.** Two runs of
  the same 444-tile slide with the same instructions gave 30 and 10 tumour
  tiles (IoU 0.21), and Grade Group 2 and 1. Compare any change against this
  spread, not against a single run.
- **Tiling.** Tiles are now stored at the view scale, read from the pyramid
  level nearest it, and zoom/survey read full resolution from the slide.
  This is 7–11x faster on 40x slides. View images differ from the old ones
  by about 2–6 grey levels, and the density grids correlate at 0.99.

## The written answer against the pathology reports (2026-11-25)

Until now only `diagnosis_code` was scored, against the slide's recorded
class. The text — grade, in-situ component, lymphovascular invasion — was
never checked. `php artisan v2:written-check` now compares it, field by field,
with the case's pathology report: the TCGA reports (OCR text, Kefeli et al.
2024) and the GDC record, read into `resources/reference/v2_written_reports.json`
by `scripts/v2_report_reference.py`. Every reference value carries the
sentence it was read from. The extraction was audited by hand on the 88
evaluated patients; the other ~600 breast patients are extracted the same way
but not audited.

- **The report describes the case; a run reads one slide.** A feature the
  report found and the slide does not show is "not on this slide", not an
  error. Normal-tissue blocks (TCGA sample type 11, "-11A") are not compared at
  all: the report describes the tumour, not that block. The breast runs
  #5–#9 and #48–#54 are on such blocks, and were rightly read as benign.
- **First measurement, runs #1–#129, 93 tumour slides with a report:**
  type 83 agree, 6 close, 4 disagree. Grade 49 agree, 10 close (a written
  range that includes the report's grade), 20 one step off, 4 further off,
  4 not stated. In situ (breast) 17 agree, 3 written as possible, 4 not on the
  slide, none written present when the report has none. LVI was not stated in
  29 of 44: the instructions never asked for it.
- **Prostate**: all three Gleason 3+3 cases were written 3+4, and pattern 5
  was missed in three (4+5 → 4+3 twice, 5+3 → 3+3). The view images are about
  10×, where tangentially cut pattern-3 glands look poorly formed. Rule: every
  reported pattern must be seen on a zoom image, small separate glands with
  lumens are pattern 3, and pattern 5 is looked for in the most cellular areas.
  The tissue was not re-read at 40× for these cases: the rule is the ISUP
  definition, guards both directions, and must be proved on other slides.
  The report's Gleason covers the whole gland, so one slide can differ.
- **Glioma**: two anaplastic oligodendrogliomas were written grade 2
  "favoured" with mitoses not counted; two anaplastic astrocytomas were
  written grade 4 on microvascular proliferation; two GBMs grade 3. Rule:
  count mitoses on at least five zooms of the most cellular areas and write
  the count before choosing grade 2 or 3.
- **Lung**: the answers used IASLC grades, the reports differentiation
  (well / moderately / poorly), so the two could not be compared; two
  well-differentiated squamous carcinomas were written moderately. Rule: write
  the differentiation as a report does, plus the IASLC grade for adenocarcinoma.
- **Breast**: grades were often hedged ("high grade", "grade 2–3"). Rule: score
  the three Nottingham components and write one grade, saying which component
  was estimated.
- **Format**: `report` in result.json (grade, grade_basis, gleason, in_situ,
  lvi) is required by the validator, kept in final.json and view.json, and is
  what `v2:written-check` reads first. Line 4 of the summary states the same.
- **Not yet proved.** Every prostate, brain and lung slide in the archive had
  already been run, so the new rules for them can only be re-run on their own
  tuning slides. Unseen slides exist only for breast:
  `php artisan v2:evaluate --queue --written --classes=IDC,ILC --per-class=N`.

## Wrong answers on the list, 2026-12-07

Four runs show "wrong". Two were not readings and two were not the model in use:

- **#134 (TCGA-E2-A1IJ, ILC → "IDC — pending") and #135 (ILC → "ILC — pending",
  counted correct).** The account's access was cut mid-reading ("Your
  organization has disabled Claude subscription access"). The model writes
  result.json batch by batch, so a well-formed draft existed, and the job
  finalized it because "validation decides" after an error ending. Fixes: an
  error ending is never finalized; the session is resumed to finish the reading,
  and the run fails if it cannot (RunV2Diagnosis::unfinished). The validator
  rejects a summary, diagnosis or grade basis that is only a placeholder, a
  summary under four lines, and a line 1 that does not start with the code
  (162 of 162 finished summaries pass; only #134 and #135 fail).
- **#167 (LGG → NORMAL) and #177 (PRAD → BENIGN)** were the Sonnet arm of the
  speed test (E3), with 0–1 zooms. The model in use was right on both slides.
  Not studied further: that model is not used.

### Run #129 — TCGA-OL-A66K, recorded ILC, answered IDC (0.85), held-out

- **Report:** invasive lobular carcinoma, SBR grade II, with LCIS and ALH.
- **Tissue at 20× (its own and the survey crops):** single files, loosely
  cohesive cords and small rounded lumen-less nests of plump cells with
  vesicular nuclei; many cells hold a clear **intracytoplasmic vacuole** that
  pushes the nucleus into a crescent, and the cords are edged by **retraction
  clefts**. No space ringed by polarised cells. Pleomorphic ILC, as recorded.
  Its "DCIS vs UDH" focus (P347) is a solid fill of small, uniform, loosely
  cohesive cells expanding the spaces: LCIS, as the report says.
- **Why wrong:** it judged lumens on views (~10×) — "lumens are seen in many
  areas" — with two zooms on 367 tiles. The rule asked for three zooms only
  before an ILC call, not before IDC, and never said what a true lumen is.
- **Changes:** zoom three areas before **either** type and decide lumens on
  zooms only; a true lumen is ringed by several cells with apical cytoplasm
  facing it; intracytoplasmic vacuoles, retraction clefts and encircled benign
  ducts are not lumens (and vacuoles point to ILC). The in-situ component
  usually shares the invasive type; a monotonous fill is never UDH. Guarded
  both ways: true lumens still make pure ILC unlikely (#36).

### Held-out check of that rule (prompt 977e4c191f, runs #184–#193)

Ten unseen slides, blind: IDC 4 correct and 1 SUSP (0.40, partial); **ILC 2
correct and 3 wrong, all answered IDC at 0.80–0.88.** The rule did not work.
Every ILC the model got right in any run (15) was described as "discohesive";
none of the four it got wrong was. In all three new misses the model named
lobular features and overrode them with lumens "focally":

- **#189 (TCGA-E2-A1L8):** its lumen (P068) is the lumen of a duct lined by
  atypical cells — a structure it itself called "in situ: possible". Around it,
  single plasmacytoid cells among lymphocytes.
- **#190 (TCGA-OL-A66J):** cords one to three cells wide in dense collagen,
  loosely spaced, vacuolated cells, no ring of polarised cells in its crops.
- **#192 (TCGA-D8-A1XO):** single files and loose cords full of
  intracytoplasmic lumina with central pink mucin dots — the mimic the rule
  named — written as "focal small tubules/lumens".
- Two zooms each, against "three areas": the rule sat in a long paragraph.

Changes (four-step rule): look at invasive tumour on at least three zooms;
count lumens in the invasive tumour only — a duct's lumen, and any structure
called in situ, never counts; judge cohesion cell by cell (straight shared
borders and smooth edges against loose, unevenly spaced cells without an
edge); decide — lumens in two or more invasive areas give IDC, a lobular
pattern with lumens in at most one focus gives ILC, smooth-edged nests and
sheets give IDC even without lumens. Line 2 states "true lumens in N of M
invasive zoom areas", and a type chosen against the other's features is
capped at 0.75. The IDC side: 8 of 23 IDC summaries mention single files or
vacuoles, so neither decides the type alone. Slides 1259, 1279 and 1242 are
tuning samples.

**Held-out check of the four-step rule (prompt 44ddc1684a, runs #194–#205):**
12 unseen slides, blind: **IDC 6 of 6, ILC 5 of 6** (was 4/5 and 2/5). All
twelve stated the lumen count in line 2 ("true lumens in 0 of 7 invasive
zoom areas"). The miss, #201 (IDC 0.70), kept to the cap and named ILC as not
excluded — and wrote that the overview, the sheets and 11 of 12 survey crops
"failed to load". Its session shows every image delivered (63 of 63, no
error). Ten runs have made this claim (#65, #70, #80, #89, #96, #119, #120,
#146, #201, #205), all on slides of 119–1,051 tiles: the images read early
seem no longer to be in view by the time the answer is written. Still open:
record what the survey crops show as they are read, as the sheets already
are.

## The independent type check (2026-12-07)

A rule in the prompt could not stop the ILC → IDC error: the first reading
decides at the end of a long session, from images it may no longer see. So
the type of a breast carcinoma (IDC, ILC, MIXED) is read a second time by a
fresh session that sees only twelve 40x crops of the invasive tumour, cut by
the tool across the tumour the first reading drew and away from what it
called in situ or normal (#189's lumen was a duct's), and is not told the
first answer (`resources/prompts/v2_type_check.md`, `typeCheck()`). A type
stands only when both agree; otherwise the run says "type not confirmed —
E-cadherin needed" and scores as tumour found, type open.

**Run on all 56 finished IDC/ILC runs** (`php artisan v2:type-check`; 25–50 s
each with a slide copy, 14 s of it the model; through the Drive mount the
crops took 500 s):

- First reading right 50 of 56; second reading right 49 of 56.
- **Confirmed 48 (86%), right 46 of 48.** Wrong first readings caught: 4 of 6
  (#129, #136, #189, #192). Missed: #190 and #201, where both readings said IDC.
- Cost: four right answers lost their confirmation (#19 undecided; #34, #36,
  #55 IDC read ILC by the second).
- **Held-out only (45 runs, the fair measure — the check was written after
  studying #129/#189/#190/#192):** confirmed 42, right 41 (98%); not confirmed
  3 (#34, #55 right, #136 wrong); confirmed wrong 1 (#201).

So the list goes from 6 wrong to 2 wrong, at the price of 4 right types shown
as unconfirmed. The type is never certain on H&E; the check makes the
platform say so when it is not.

**The two the check missed, #190 and #201, both readings IDC.** Their crops at
40x: #190 is pleomorphic ILC in solid and alveolar nests — large plasmacytoid
cells, gaps between them inside the nests, intracytoplasmic lumina with mucin
dots; #201 is nests of clear cells in collagen with single cells between them,
and its report has extensive LCIS. Both readers judged the nests by their
smooth outer edge, which step 4 of the rule itself sent to IDC ("smooth-edged
nests give IDC even without lumens"). The check catches what one reading gets
wrong by chance (images out of view, one focus of lumens), not what the rule
gets wrong, because both readings share it. Change (both prompts): a nest is
judged inside, not by its outline; lumen-less nests give IDC only when their
cells are cohesive inside with few intracytoplasmic lumina; loose cells with
many are alveolar or solid ILC, the more so with LCIS on the slide. The risk
is the other way: #34, #36 and #55 (IDC) already drew an ILC second reading.
Slide 1134 is a tuning sample.

**Withdrawn the same day — it made things worse.** With the nest rule in
both prompts (5bdc4b754c):
- The check, redone on the 56 runs: every wrong first reading caught (6 of
  6) and every confirmed answer right (38 of 38) — but 12 right IDC answers
  drew an ILC second reading (#15, #16, #19, #33, #34, #36, #55, #133, #194,
  #196, #197, #199), so only 68% were confirmed.
- New unseen slides (#207–#211): two IDC answered ILC and **confirmed** by the
  check (#207, #209) — the worst outcome, a wrong type marked confirmed, because
  both readings shared the new bias. Seven more (#212–#218) failed for disk
  space: the check's slide copies and the batch ran at once on 1.4 GB free.
- Both prompts are back to 44ddc1684a / the first check prompt. "Loose cells
  inside a nest" is not a feature the model reads reliably at 20-40x; pushed
  towards ILC it took high-grade IDC with it. What stays: #190 and #201 are
  alveolar/solid ILC that H&E alone, read this way, calls ductal.

**Four wrong types confirmed by both readings (#190, #201, #211, #214),**
three ILC called IDC and one IDC called ILC. A third, truly different reader
was looked for: the trained IDC/ILC model (experiments/idc-vs-ilc) refused
#211 as unfamiliar, has no reading of the other three (training sites,
likely training patients), falls to AUC 0.83 on unseen laboratories, and
needs a GPU for its features. Not usable here. What did separate them: the
second reading's confidence. All four were confirmed at 0.55–0.65; of 52
right confirmed types, 41 were at 0.70 or above. So agreement now confirms
only at 0.70 (`type_check.min_confidence`, applied when read, so no run is
checked again): the four become "type not confirmed", eleven right types
lose their confirmation. The threshold was chosen on these runs; it must be
checked on new ones before it is trusted.

**The prompt rules of 2026-12-07 are withdrawn (2026-12-08): the first
reading typed breast carcinoma worse with them.** First-reading IDC/ILC, by
prompt version, latest attempt of each run:

| prompt | right | IDC↔ILC swapped |
|---|---|---|
| up to a6cee69400 (runs #1–#133) | 31 | 1 |
| 977e4c191f, 44ddc1684a, f3ad4ab691 (runs #134–#218) | 27 | 8 (+2 SUSP) |

ILC alone went from 13 of 14 to 13 of 20, seven of the eight swaps ILC read
as IDC. The slides differ (later batches took what was left unseen), so this
does not prove the rules did it, but the misses fit step 4 ("smooth-edged
nests give IDC even without lumens") and nothing measured shows the rules
helped. The prompt is back to a6cee69400 word for word. Kept, because they
are code, not instructions: drafts are never answers, the validator,
viewer files, the type check. To settle it: run both prompts on the same
slides — the swapped ones and as many right ones — once the weekly usage
limit allows. The type-check readers' prompt still carries the four steps;
it is to be tested the same way.

**The A/B, same day, settled it the other way — f3ad4ab691 is live again.**
Both prompts read the same 16 slides at once, blind, without the type check
(runs #223–#254, listed and counted as comparison runs): the 8 slides
f3ad4ab691 had swapped, and 8 it had typed right.

| | 8 hard slides | 8 others | all |
|---|---|---|---|
| a6cee69400 | right 0, swapped 8 | right 8 | 8 right, 8 swapped |
| f3ad4ab691 | right 2, swapped 4, SUSP 1, void 1 | right 8 | 10 right, 4 swapped |

The drop seen across batches came from harder slides, not from the rules;
withdrawing them was the mistake. Both prompts miss most of the hard ILC
(7 of 7 and 4–5 of 7): alveolar and solid ILC read as ductal is a limit of
the reading itself, which only E-cadherin settles. #250 was voided by the
integrity check (a read outside its folder): counted as failed, as it should.

Slide 1597 (TCGA-E1-A7YD, recorded LGG) is under label review: three readings
found glomeruloid microvascular proliferation in two places (P312, P499 at
20x) with bizarre giant cells — grade 4 histology on this slide.

## Diagnostic 3: the six slides V2 never typed right, read by Codex (2026-12-17)

Diagnostic 3 is the same pipeline read by the Codex CLI (gpt-6.3-astra,
reasoning high; checked in every session log). It read the six breast slides
on which no V2 reading was ever right, once each:

| run | slide | recorded | V2 readings | Diagnostic 3 | type check | result |
|---|---|---|---|---|---|---|
| #260 | 1143 TCGA-AO-A0J9 | ILC | IDC ×3, partial ×1 | ILC 0.87 | ILC 3/3 | correct |
| #265 | 1198 TCGA-BH-A2L8 | ILC | IDC ×2, partial ×1 | ILC 0.75 | ILC 3/3 | correct |
| #261 | 1133 TCGA-AC-A62Y | ILC | IDC ×3 | ILC 0.73 | IDC 3/3 | partial |
| #263 | 1259 TCGA-E2-A1L8 | ILC | IDC ×2, partial ×1 | IDC 0.73 | ILC 2, MIXED 1 | partial |
| #264 | 1279 TCGA-OL-A66J | ILC | IDC ×2, failed ×1 | IDC 0.75 | IDC 3/3 | wrong |
| #262 | 1552 TCGA-PL-A8LX | IDC | ILC ×2, partial ×1 | PAP 0.70 | — | wrong |

Run #259 (1143) is listed as failed: the audit did not know Codex's code-mode
cell (`tool_call` "exec") and voided it; every command inside the cell was
already recorded and checked on its own. The cell is now `CodeCell`, allowed
as a container only.

- **#263, #264:** "true lumens in 9 of 33" and "5 of 28" invasive zoom areas,
  read at 20x; step 4 then gives IDC. Whether those rings were tumour or
  benign ductules caught in the tumour cannot be told at 20x.
- **#261:** the first reading saw no lumen in 50 areas and called ILC; all
  three readers called IDC from "cohesive nests and solid sheets" — the nest's
  outline again (#190, #201).
- **#262:** "freezing-type artefact obscures myoepithelial detail … to exclude
  papillary DCIS" in line 5, and yet a benign code at 0.70. A cellular lesion
  whose myoepithelium cannot be seen is not assessable as benign.

**Change: the `breast-carcinoma-typing` Codex skill**
(`resources/codex-skills/`, installed into the run folder's `.agents/skills`,
read-only, hash-checked; Diagnostic 3 breast runs only, off unless the run or
`V3_CODEX_SKILLS` names it). It is not one more rule in the prompt: it gives
the first reading 40x crops (`zoom … --hi`, 0.25 µm/px), which it never had;
makes it write one line per invasive area (verified lumens, ICL, cohesion
inside the nests, a D/L/? call) before deciding; counts lumens only when a
ring of tumour cells has no myoepithelial layer; weighs D against L areas
with LCIS/DCIS as one point each, with guards both ways (files or vacuoles at
the edge of cohesive nests are not L; plasmacytoid sheets with shared borders
are D); and makes a cellular lesion with unseen myoepithelium SUSP, not
benign. The type-check readers get the same per-place criteria.

The risk is the one #207/#209 showed: a lobular push takes high-grade IDC
with it. Slides 1133, 1143, 1198 and 1552 are tuning samples (1259 and 1279
already were). The skill is measured on unseen slides, paired with Codex
without it (`v2:evaluate --queue --engine=codex --skills=…|none`), and kept
only if it is better there.

## Isolation: how the model is kept from cheating

The run folder sits inside the application, so an unscoped tool reaches .env,
the database credentials and every other run's answer. Since 562ba5e/837f263:

- The CLI rules allow Read and Glob on `./**`, Write and Edit on
  `./result.json`, and Bash only for `show`, `contours`, `zoom` and `validate`
  on `.`. Verified on the host: a read outside the folder, `cat` of a file
  outside it, and a write of any other file are refused.
- `v2_tools.py` refuses other folders and privileged subcommands when
  `V2_SANDBOX` is set. The run's copy is read-only, and its sha256 is checked
  before finalize executes it.
- Every tool call and every refusal is recorded in `tool_calls.jsonl`. A run
  is voided by any call that ran outside the limits, or by any attempt, even a
  refused one, that named something outside the folder. A refused call that
  stayed inside the folder had no effect and does not void the run.
- The case details the model receives are checked for the slide's
  identifiers, its archive and its recorded diagnosis, and the run is refused
  if any appear.
- Evaluation batches run blind: organ and stain only. BRACS slides have no age
  or race and TCGA slides do, so demographics alone would reveal the archive.
- Since 2026-12-16 no run sends age, sex, race or notes unless
  `v2_diagnose.clinical_context.send` is on, and then only admin runs on
  public-archive slides (`V2DiagnoseRunner::sendsClinicalContext`). The leak
  check also refuses the case's GDC primary diagnosis (as a phrase and word by
  word), every disease and category name in the archive, and diagnosis words
  and codes (`V2DiagnoseRunner::DIAGNOSIS_TERMS`).
- This file lived in `resources/prompts/` until 2026-12-16, where any `.md`
  could be named as a prompt variant. It names real slides with their answers,
  so it moved to `docs/v2-diagnose/`, and a variant must now be
  `resources/prompts/experiments/<file>.md`.
- Audit of runs #1–#32, from the CLI transcripts in
  `/var/lib/histo-claude/.claude/projects/`: no access outside a run folder.

## Still open

- Visual archive signature: BRACS and TCGA differ in stain colour, scanner and
  pen marks, and the classes are not balanced across archives. A batch that
  mixes archives within each class is the only defence.
- Moderate confidence on the corrected cases (0.55–0.70) is appropriate:
  their final call needs immunostains.
- The new rules have not yet been measured on held-out slides.
