# Model C capability contract

What Model C (the V2 Diagnose engine on this server) really reads, what it can
answer, and what the demo portal receives about every analysis. The portal
follows this document; this server enforces it.

- Contract version: `2026-12-19.1`
- Source of truth: `config/model_c_contract.php`
- Served by: `App\Services\DemoPortal\ModelCContract`, result fields by
  `App\Services\DemoPortal\PortalOutcome`
- Built from the code on 2026-12-16 (see "How the contract was built").

## 1. Where the portal reads it

`GET /api/v1/demo-portal/capabilities` (the same document is also at
`GET /api/v1/demo/capabilities`, next to the rest of the demo API).

Authentication is the demo portal's own token, exactly like the other demo
endpoints: `Authorization: Bearer <DEMO_PORTAL_TOKEN>`. The GPU servers' keys are
refused (401). The response is the bare contract object (no `data` envelope):

```json
{
  "contract_version": "2026-12-19.1",
  "generated_at": "2026-12-16T20:00:00Z",
  "engine": {"code": "model_c", "display_name": "Model C",
             "engine_version": "v2.0+m1a2b3c4d", "system_version": "0f4ffa9d9b90"},
  "organs": [
    {"routing_key": "breast", "catalog_codes": ["breast"], "display_name": "Breast",
     "supported": true, "unsupported_reason": null, "stains": ["H&E"],
     "outputs": [{"code": "IDC", "display_name": "Invasive carcinoma of no special type (ductal)", "category": "malignant"}],
     "model_version": "v2.0+m1a2b3c4d/pf3ad4ab691"}
  ],
  "open_questions": ["..."]
}
```

The portal should fetch it when an administrator opens the organ catalog and
at least daily, keep the last good copy, and compare `contract_version` to see
whether anything changed. It is cached for 5 minutes (`Cache-Control: private,
max-age=300`).

## 2. Organs

One engine and one prompt (`resources/prompts/v2_diagnose.md`) read every
organ. The prompt names diagnosis codes for four organs only, and those four
are the organs Model C has been run and scored on
(`docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md`: breast from run #1, then the brain,
lung and prostate batch of runs #56-#115).

| routing_key | catalog_codes | Supported | Stains | Organ name sent to the engine |
|---|---|---|---|---|
| `breast` | `breast` | yes | H&E | Breast |
| `lung` | `lung` | yes | H&E | Lung |
| `prostate` | `prostate` | yes | H&E | Prostate |
| `brain` | `brain` | yes | H&E | Brain |
| `colon` | `colon` | **no** | none | (never sent) |

- `routing_key` is what the portal sends as `organ` when it submits an
  analysis. Any of the `catalog_codes`, the display name and the engine name
  are accepted too (case, spaces, `-` and `_` ignored).
- `colon` is in the portal catalog (hcma-ai `OrganCatalogSeeder`) but Model C
  has never been run or scored on colon, and no outputs are defined for it, so
  it is listed with `supported: false`. This server's organ list calls the
  organ "Bowel"; it is **not** merged with colon: Model C analyses neither
  (owner's decision of 2026-12-16, section 7).
- Any other organ (kidney, liver, bowel, ...) is not in the contract at all.
- Rule for the portal (owner's decision of 2026-12-16): which organs users see
  is the portal admin's choice. The portal admin may show or hide every organ
  of the Main Server catalog, including one that is missing from `organs` or
  listed with `supported: false`. Such an organ may be shown to users, but its
  slides are **never sent** to this server for analysis; if one is sent anyway
  it is refused with 422 `UNSUPPORTED_ORGAN` and nothing is created.

Stains: only H&E. Accepted spellings: `H&E`, `HE`, `H and E`, `H & E`,
`Hematoxylin & Eosin`, `Hematoxylin and Eosin`, and the `Haematoxylin` forms
(case ignored). **The stain is required** (owner's decision of 2026-12-16: a
sample is never analysed without its stain). A request with no stain (the
field missing, null or blank) is refused with 422 `STAIN_REQUIRED` and nothing
is created or queued; a portal run that reaches the engine's job without a
stain is refused there too and ends `not_analyzed` (section 4.2). The engine is
never told "stain not provided" for a portal run.

`model_version` is the same for every organ, because one engine and one
prompt read them all: `<engine_version>/p<prompt_version>`.

## 3. Outputs per organ (the terms shown to users)

The engine answers with one `diagnosis_code`. `category` is one of
`malignant | benign | normal | other`. The display names below are what the
portal should show.

**Breast**

| Code | Shown as | Category | Result state |
|---|---|---|---|
| IDC | Invasive carcinoma of no special type (ductal) | malignant | suspicious |
| ILC | Invasive lobular carcinoma | malignant | suspicious |
| MIXED | Mixed ductal and lobular carcinoma | malignant | suspicious |
| DCIS | Ductal carcinoma in situ | malignant | suspicious |
| LCIS | Lobular carcinoma in situ | malignant | suspicious |
| MUC | Mucinous carcinoma | malignant | suspicious |
| TUB | Tubular carcinoma | malignant | suspicious |
| MPC | Invasive micropapillary carcinoma | malignant | suspicious |
| MBC | Metaplastic carcinoma | malignant | suspicious |
| MED | Carcinoma with medullary pattern | malignant | suspicious |
| PHY | Phyllodes tumour | other | suspicious |
| ADH | Atypical ductal hyperplasia | other | suspicious |
| ALH | Atypical lobular hyperplasia | other | suspicious |
| FEA | Flat epithelial atypia | other | suspicious |
| SUSP | Suspicious, not diagnostic of carcinoma (further tests needed) | other | suspicious |
| FA | Fibroadenoma | benign | no_findings_in_scope |
| SA | Sclerosing adenosis | benign | no_findings_in_scope |
| PAP | Intraductal papilloma | benign | no_findings_in_scope |
| UDH | Usual ductal hyperplasia | benign | no_findings_in_scope |
| FCC | Fibrocystic change | benign | no_findings_in_scope |
| BENIGN | Benign tissue | benign | no_findings_in_scope |
| NORMAL | Normal tissue | normal | no_findings_in_scope |
| NONDX | Tissue not diagnostic | other | inconclusive |

**Lung**: LUAD Adenocarcinoma, LUSC Squamous cell carcinoma, SCLC Small cell
carcinoma, NSCLC Non-small cell carcinoma (type not determinable), ADSQ
Adenosquamous carcinoma, PSC Sarcomatoid carcinoma, PLEO Pleomorphic
carcinoma, MET Metastasis (all malignant, suspicious); PLCH Langerhans cell
histiocytosis (other, suspicious); SUSP (other, suspicious); BENIGN, NORMAL
(no_findings_in_scope); NONDX (inconclusive).

**Prostate**: PRAD Acinar adenocarcinoma (with Gleason score and grade group),
and its synonyms ACINAR and PCA (malignant, suspicious); SUSP (suspicious);
BENIGN, NORMAL (no_findings_in_scope); NONDX (inconclusive).

**Brain**: GBM Glioblastoma (CNS WHO grade 4), LGG Lower-grade diffuse glioma
(grade 2-3), and the glioma names the engine may give instead (ASTRO, OLIGO,
ODG, OA, DA, AA, AO), PXA Pleomorphic xanthoastrocytoma, MET Metastasis (all
malignant, suspicious); MEN Meningioma (other, suspicious); SUSP
(suspicious); BENIGN, NORMAL (no_findings_in_scope); NONDX (inconclusive).

A test (`DemoPortalApiTest::test_every_code_the_engine_is_told_to_give_is_in_the_contract`)
reads the live prompt and fails if it names a code the contract does not list,
so the two cannot drift apart silently.

The written diagnosis (`diagnosis.label`) and the summary are free text from the
engine and may be more specific than the code (subtype, grade).

## 4. Result fields

`GET /api/v1/demo/analyses/{reference}/result` keeps every field it had and
adds:

```json
{
  "status": "completed | failed",
  "result_state": "suspicious | inconclusive | no_findings_in_scope | not_analyzed",
  "not_analyzed_reason": null,
  "confidence": {"value": 0.83, "scale": "0-1", "band": "high", "source": "model_c.diagnosis_confidence", "meaning": "..."},
  "timings": {"received_at": "ISO", "processing_started_at": "ISO", "processing_finished_at": "ISO", "result_available_at": "ISO"},
  "engine": {"code": "model_c", "engine_version": "v2.0+m1a2b3c4d", "system_version": "0f4ffa9d9b90", "prompt_version": "f3ad4ab691"},
  "error": null,
  "follow_up": [{"code": "MYOEPITHELIAL_STAIN", "message": "A myoepithelial stain (p63 or SMMHC) with CK5/6 is needed before ..."}]
}
```

The status endpoint (`GET /api/v1/demo/analyses/{reference}`) also carries
`result_state`, `not_analyzed_reason` and `error` (all null while the run is
still going).

A **failed** run now answers the result endpoint with HTTP 200 and
`result_state: not_analyzed`, its reason and its error, instead of 409. A run
still in progress still answers 409 `RESULT_NOT_READY`.

### 4.1 Result state (fixed mapping)

Result state is separate from the processing status and from any review
status. It is worked out on this server from the engine's `diagnosis_code`,
the organ's outputs, and two tables in `config/model_c_contract.php`:

1. A run that failed is `not_analyzed` (reason below). A completed run with no
   code is `not_analyzed` / `analysis_failed`.
2. A code that is not among the organ's outputs is `inconclusive`. An answer
   the contract does not know is never shown as "no findings".
3. A code listed in `state_by_code` takes that state: SUSP, ADH, ALH, FEA, PHY,
   MEN and PLCH are `suspicious`; NONDX is `inconclusive`.
4. Otherwise the code's category decides: malignant is `suspicious`, benign and
   normal are `no_findings_in_scope`, other is `inconclusive`.

Colour bands (Task 11): suspicious red, inconclusive amber,
no_findings_in_scope green, not_analyzed grey.

A breast carcinoma whose type the independent second reading did not confirm
stays `suspicious` (a tumour was found; only its type is open). Its confidence
shows the doubt (4.3).

### 4.2 Not analysed: reasons and errors

`not_analyzed_reason` is set only when `result_state` is `not_analyzed`.
`error` is `{code, message}` with a fixed message; nothing from the run's own
log is ever sent.

| error.code | not_analyzed_reason | When | message |
|---|---|---|---|
| UNSUPPORTED_ORGAN | unsupported_organ | the organ is not supported (refused at submission with 422, or at the start of the run if the contract changed in between) | Model C does not analyse this organ. |
| UNSUPPORTED_STAIN | unsupported_stain | the stain is not listed for the organ | Model C does not analyse this stain for this organ. |
| STAIN_REQUIRED | unsupported_stain | no stain was given (refused at submission with 422, or at the start of the run for a run created without one) | A slide is analysed only with its stain. Send the stain with the request. |
| POOR_QUALITY | poor_quality | tiling found no tissue on the slide | The slide holds too little readable tissue to be analysed. |
| SLIDE_NOT_READABLE | poor_quality | the slide file could not be read | The slide could not be read. |
| SERVICE_UNAVAILABLE | service_unavailable | the engine gave no result, its usage limit or access ended the call, the server ran out of disk space, or the slide's preparation waited too long | The analysis service was not available. Submit the slide again later. |
| ANALYSIS_FAILED | analysis_failed | anything else (the result failed validation, an integrity check failed, a timeout) | The analysis could not be completed. |

`POST /api/v1/demo/analyses` answers 422 with `error.code` STAIN_REQUIRED,
UNSUPPORTED_ORGAN or UNSUPPORTED_STAIN and creates no run and queues nothing.
A request with no stain is refused first, before the reference is looked up,
whatever else it says (even a reference already submitted). Organ and stain
are matched against the lists in section 2; the text the portal sent is never
stored or sent to the engine, only the contract's own names. Organ is at most
64 characters of letters, digits, spaces, `-` and `_`; stain at most 40 of
letters, digits, spaces, `&` and `-`; anything else is VALIDATION_FAILED.

### 4.3 Confidence (one number, computed once here)

- `value`: the engine's own confidence in its `diagnosis_code`, 0 to 1, rounded
  to 3 places. The engine writes it under fixed calibration rules in the
  prompt: no carcinoma or in-situ code below 0.65 (a weaker reading must be
  SUSP), above 0.9 only for very clear, typical morphology.
- For a breast carcinoma (IDC, ILC, MIXED) whose type the independent second
  reading did not confirm (type check disputed, undetermined or low
  confidence), `value` is the lower of that and the share of second readers
  who gave the same type, and `source` says so.
- `scale`: always `"0-1"`.
- `band`: `high` at 0.80 and above, `moderate` from 0.65, `low` below 0.65
  (`confidence_bands` in the config).
- `source`: `model_c.diagnosis_confidence` or `model_c.type_check_agreement`.
- `meaning`: a sentence for the reader; the confidence is not a probability of
  disease and not a validated clinical measure.
- `diagnosis.confidence` (the old field) is the same number as
  `confidence.value`, so there is only one confidence.
- `confidence` is null for a run that was not analysed.

The portal stores it once and never recomputes it.

### 4.4 Timings

All ISO-8601 UTC (`Z`). New columns on `v2_diagnoses`
(migration `2026_12_16_200001`):

- `received_at`: when the request was accepted (set when the run is created).
- `processing_started_at`: when a worker first took the run up. A run parked
  on the engine's usage limit and resumed later keeps its first start.
- `processing_finished_at`: when the analysis ended, answered or failed.
- `result_available_at`: when the result could be fetched: after the portal's
  copy of the result was made, or when the failure was recorded.

Runs from before these columns fall back to `created_at`, `started_at`,
`finished_at` and the time the portal export was written.

### 4.5 Engine

- `code`: `model_c`.
- `engine_version`: the pipeline release (`MODEL_C_ENGINE_VERSION`, default
  `v2.0`) plus `+m` and 8 hex of a hash of the underlying model id. A change of
  model changes the version; the model's and provider's names never reach the
  portal (the result's text also has any vendor name replaced by "Model C").
- `system_version`: this server's code version: `MODEL_C_SYSTEM_VERSION` if set,
  otherwise the git commit the server runs (12 hex), otherwise `unknown`.
- `prompt_version`: the first 10 hex of the sha1 of the prompt file the run was
  read with.

All three are recorded on the run when its analysis starts, so a later
deployment never rewrites what an old result says.

### 4.6 Follow-up (contract `2026-12-19.1`)

`follow_up` is a list of the tests the answer itself says are needed before
it is relied on. Each item is `{code, message}`: `code` is fixed and the
portal words it in its own languages; `message` is the English sentence, for a
code the portal does not know yet. The list is empty (`[]`) when there is
none, and always empty for a run that was not analysed.

| code | When | message |
|---|---|---|
| MYOEPITHELIAL_STAIN | a breast answer of PAP (intraductal papilloma) | A myoepithelial stain (p63 or SMMHC) with CK5/6 is needed before this papillary lesion is called benign, to rule out papillary carcinoma and carcinoma within a papilloma. |

The papillary item is a fixed rule of this server, not part of the reading:
every breast PAP answer carries it, as practice asks of a papillary lesion
(`config/v2_diagnose.php`, `stain_note`). It was added on 2026-12-19 after two
invasive carcinomas were answered PAP; it is kept on the run when the run
finishes, so a result from before that date names no follow-up. The result
state is unchanged by it (section 7, question 3).

The portal shows the follow-up next to the diagnosis, not behind a "details"
control, and prints it on the report.

## 5. What is never sent

- No age, sex, race or notes reach the engine from this server by default
  (`v2_diagnose.clinical_context.send`, default false). Even when that is
  turned on, only admin research runs on public-archive slides send them;
  portal runs never do. The portal sends none of them in the first place.
- Organ and stain only from the lists above.
- Case details naming a diagnosis are refused before the slide is read
  (`V2DiagnoseRunner::blindingLeaks`).
- The model name, the provider, prompts, transcripts, costs and the run's own
  log stay on this server.

## 6. How it changes

1. Change `config/model_c_contract.php`: an organ becomes supported only when
   its outputs are defined there, the prompt names them, and scored runs on
   it exist.
2. Bump `contract_version` (date + counter, e.g. `2026-12-20.1`).
3. Run `php artisan test`: the contract test fails if the prompt names a code
   the contract does not list.
4. Deploy. The portal sees the new `contract_version` on its next fetch.
   `engine_version`, `system_version` and `prompt_version` change by
   themselves when the model, the code or the prompt changes.

## 7. Open questions for the owner

Served in `open_questions` (contract `2026-12-19.1`):

1. **NONDX** (tissue not diagnostic) is `inconclusive`, not `not_analyzed` /
   `poor_quality`, because the engine did read the slide. Confirm.
2. **Atypia, phyllodes, meningioma, Langerhans cell histiocytosis and SUSP**
   are `suspicious` (red). Confirm the red band is wanted for them.
3. **PAP with its follow-up** stays `no_findings_in_scope` (green) while it
   names a follow-up test needed to rule out carcinoma (section 4.6).
   Confirm, or report it as `inconclusive` until that test is done.

### Decided by the owner on 2026-12-16

These were open questions in contract `2026-12-16.1` and are no longer served
in `open_questions`:

- **Stain is required.** A sample is never analysed without its stain. A
  request with no stain (missing, null or blank) is refused with 422
  `STAIN_REQUIRED` and nothing is created or queued. A portal run that reaches
  the job (`RunV2Diagnosis`) without a stain is refused before any work is done
  and reported `not_analyzed` / `unsupported_stain` with error
  `STAIN_REQUIRED`. Admin research runs on this server are unchanged.
- **Organ visibility is the portal admin's choice.** The portal admin can show
  or hide every organ of the Main Server catalog. Organs Model C does not
  analyse may be shown to users, but their slides are never sent for analysis.
  Who may switch an organ to `supported: true` is unchanged: only this
  contract does, under the rules of section 6.
- **Colon and Bowel** are not merged. Model C analyses neither; `colon` stays
  its own entry with `supported: false`, and whether either is shown to users
  is the portal admin's choice like any other organ.

## 8. How the contract was built

- `resources/prompts/v2_diagnose.md`, the `diagnosis_code` rule: the codes per
  organ (breast, brain, lung, prostate) and the codes for any organ (BENIGN,
  NORMAL, NONDX).
- `app/Models/V2Diagnosis.php`: the codes the evaluation scores as carcinoma,
  benign lesion and atypia, and the glioma, lung and prostate synonyms it
  accepts (`SAME`, `NEAR`), which the engine has given in practice.
- `docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md`: the organs actually run and scored.
- `app/Services/DemoPortal/DemoAnalyses.php`: the organ used to fall back to
  any free text; it now comes only from this contract.
- `config/diagnosis_models.php` describes a different model (the IDC/ILC linear
  classifier of the AI workflow page). Model C does not use it.
