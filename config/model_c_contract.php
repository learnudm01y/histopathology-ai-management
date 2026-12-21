<?php

/*
|--------------------------------------------------------------------------
| Model C capability contract (served to the demo portal)
|--------------------------------------------------------------------------
|
| What Model C (the V2 Diagnose engine: app/Services/V2DiagnoseRunner.php and
| resources/prompts/v2_diagnose.md) really reads, in the portal's terms. The
| portal fetches it from GET /api/v1/demo-portal/capabilities (also
| /api/v1/demo/capabilities) and must not send a slide for analysis unless
| its organ is listed here with supported: true (which organs users see is
| the portal admin's choice). Explained in docs/portal/MODEL_C_CONTRACT.md —
| read that before changing anything here.
|
| Built from the code, 2026-12-16:
|   - The engine is one prompt for every organ. It names its diagnosis codes
|     for breast, brain, lung and prostate only (v2_diagnose.md, the
|     `diagnosis_code` rule), and those four are the organs it has been run
|     and scored on (docs/v2-diagnose/V2_DIAGNOSE_LESSONS.md: breast runs from
|     #1, the brain/lung/prostate batch #56-#115).
|   - "Other organs: the usual abbreviation" in the prompt is not a supported
|     organ: no outputs are defined for it and no run has been scored.
|   - config/diagnosis_models.php is a different model (the IDC/ILC linear
|     classifier of the AI workflow page). Model C does not use it.
|
| Changing this file changes what the portal may offer. Bump contract_version
| on every change (date + counter) so the portal can tell it has a new one.
*/

return [

    'contract_version' => '2026-12-19.1',

    'engine' => [
        'code' => 'model_c',
        // The pipeline's own release. engine_version as served is this plus a
        // short fingerprint of the underlying model id (ModelCContract::
        // engineVersion), so a model change shows as a version change without
        // the provider's name ever reaching the portal.
        'version' => env('MODEL_C_ENGINE_VERSION', 'v2.0'),
    ],

    // The deployed code's version. Empty: read from the git checkout (HEAD's
    // commit, 12 hex). Set it on a server deployed without .git.
    'system_version' => env('MODEL_C_SYSTEM_VERSION'),

    // Confidence bands (PortalOutcome::confidence). 0.65 is the floor the
    // prompt sets for any carcinoma or in-situ code (its calibration rule);
    // 0.80 is where the engine's "clear, typical morphology" starts.
    'confidence_bands' => [
        'high'     => 0.80,
        'moderate' => 0.65,
    ],

    // Stains the engine reads, with the spellings accepted for each. A portal
    // request must name one of these: a sample is never analysed without its
    // stain (owner's decision, 2026-12-16), so a request with no stain is refused
    // (STAIN_REQUIRED), and so is any other stain (UNSUPPORTED_STAIN).
    // Matching ignores case and spaces.
    'stains' => [
        'H&E' => ['h&e', 'he', 'h and e', 'h & e', 'hematoxylin & eosin', 'hematoxylin and eosin',
                  'haematoxylin & eosin', 'haematoxylin and eosin'],
    ],

    // How each output category maps to the portal's result state. Codes in
    // state_by_code take precedence. Anything unlisted is inconclusive: an
    // answer outside the organ's outputs is never shown as "no findings".
    'state_by_category' => [
        'malignant' => 'suspicious',
        'benign'    => 'no_findings_in_scope',
        'normal'    => 'no_findings_in_scope',
        'other'     => 'inconclusive',
    ],
    'state_by_code' => [
        'SUSP'  => 'suspicious',            // suspicious, needs further tests
        'ADH'   => 'suspicious',            // atypia: a lesion a pathologist must see
        'ALH'   => 'suspicious',
        'FEA'   => 'suspicious',
        'PHY'   => 'suspicious',            // phyllodes: benign to malignant, needs grading
        'MEN'   => 'suspicious',            // meningioma: a neoplasm
        'PLCH'  => 'suspicious',            // Langerhans cell histiocytosis: a neoplasm
        'NONDX' => 'inconclusive',          // tissue not diagnostic
    ],

    /*
    | Organs, by the portal's routing key. catalog_codes are the portal catalog
    | keys that route here (hcma-ai OrganCatalogSeeder: breast, lung, colon,
    | prostate, brain). engine_organ is the organ name the engine is given
    | ({{ORGAN}} in the prompt).
    */
    'organs' => [

        'breast' => [
            'catalog_codes' => ['breast'],
            'display_name'  => 'Breast',
            'engine_organ'  => 'Breast',
            'supported'     => true,
            'unsupported_reason' => null,
            'stains'        => ['H&E'],
            'outputs' => [
                ['code' => 'IDC',    'display_name' => 'Invasive carcinoma of no special type (ductal)', 'category' => 'malignant'],
                ['code' => 'ILC',    'display_name' => 'Invasive lobular carcinoma', 'category' => 'malignant'],
                ['code' => 'MIXED',  'display_name' => 'Mixed ductal and lobular carcinoma', 'category' => 'malignant'],
                ['code' => 'DCIS',   'display_name' => 'Ductal carcinoma in situ', 'category' => 'malignant'],
                ['code' => 'LCIS',   'display_name' => 'Lobular carcinoma in situ', 'category' => 'malignant'],
                ['code' => 'MUC',    'display_name' => 'Mucinous carcinoma', 'category' => 'malignant'],
                ['code' => 'TUB',    'display_name' => 'Tubular carcinoma', 'category' => 'malignant'],
                ['code' => 'MPC',    'display_name' => 'Invasive micropapillary carcinoma', 'category' => 'malignant'],
                ['code' => 'MBC',    'display_name' => 'Metaplastic carcinoma', 'category' => 'malignant'],
                ['code' => 'MED',    'display_name' => 'Carcinoma with medullary pattern', 'category' => 'malignant'],
                ['code' => 'PHY',    'display_name' => 'Phyllodes tumour', 'category' => 'other'],
                ['code' => 'ADH',    'display_name' => 'Atypical ductal hyperplasia', 'category' => 'other'],
                ['code' => 'ALH',    'display_name' => 'Atypical lobular hyperplasia', 'category' => 'other'],
                ['code' => 'FEA',    'display_name' => 'Flat epithelial atypia', 'category' => 'other'],
                ['code' => 'SUSP',   'display_name' => 'Suspicious, not diagnostic of carcinoma (further tests needed)', 'category' => 'other'],
                ['code' => 'FA',     'display_name' => 'Fibroadenoma', 'category' => 'benign'],
                ['code' => 'SA',     'display_name' => 'Sclerosing adenosis', 'category' => 'benign'],
                ['code' => 'PAP',    'display_name' => 'Intraductal papilloma', 'category' => 'benign'],
                ['code' => 'UDH',    'display_name' => 'Usual ductal hyperplasia', 'category' => 'benign'],
                ['code' => 'FCC',    'display_name' => 'Fibrocystic change', 'category' => 'benign'],
                ['code' => 'BENIGN', 'display_name' => 'Benign tissue', 'category' => 'benign'],
                ['code' => 'NORMAL', 'display_name' => 'Normal tissue', 'category' => 'normal'],
                ['code' => 'NONDX',  'display_name' => 'Tissue not diagnostic', 'category' => 'other'],
            ],
        ],

        'lung' => [
            'catalog_codes' => ['lung'],
            'display_name'  => 'Lung',
            'engine_organ'  => 'Lung',
            'supported'     => true,
            'unsupported_reason' => null,
            'stains'        => ['H&E'],
            'outputs' => [
                ['code' => 'LUAD',   'display_name' => 'Adenocarcinoma', 'category' => 'malignant'],
                ['code' => 'LUSC',   'display_name' => 'Squamous cell carcinoma', 'category' => 'malignant'],
                ['code' => 'SCLC',   'display_name' => 'Small cell carcinoma', 'category' => 'malignant'],
                ['code' => 'NSCLC',  'display_name' => 'Non-small cell carcinoma, type not determinable', 'category' => 'malignant'],
                ['code' => 'ADSQ',   'display_name' => 'Adenosquamous carcinoma', 'category' => 'malignant'],
                ['code' => 'PSC',    'display_name' => 'Sarcomatoid carcinoma', 'category' => 'malignant'],
                ['code' => 'PLEO',   'display_name' => 'Pleomorphic carcinoma', 'category' => 'malignant'],
                ['code' => 'MET',    'display_name' => 'Metastasis', 'category' => 'malignant'],
                ['code' => 'PLCH',   'display_name' => 'Langerhans cell histiocytosis', 'category' => 'other'],
                ['code' => 'SUSP',   'display_name' => 'Suspicious, not diagnostic of carcinoma (further tests needed)', 'category' => 'other'],
                ['code' => 'BENIGN', 'display_name' => 'Benign tissue', 'category' => 'benign'],
                ['code' => 'NORMAL', 'display_name' => 'Normal tissue', 'category' => 'normal'],
                ['code' => 'NONDX',  'display_name' => 'Tissue not diagnostic', 'category' => 'other'],
            ],
        ],

        'prostate' => [
            'catalog_codes' => ['prostate'],
            'display_name'  => 'Prostate',
            'engine_organ'  => 'Prostate',
            'supported'     => true,
            'unsupported_reason' => null,
            'stains'        => ['H&E'],
            'outputs' => [
                ['code' => 'PRAD',   'display_name' => 'Acinar adenocarcinoma (with Gleason score and grade group)', 'category' => 'malignant'],
                ['code' => 'ACINAR', 'display_name' => 'Acinar adenocarcinoma', 'category' => 'malignant'],
                ['code' => 'PCA',    'display_name' => 'Prostate adenocarcinoma', 'category' => 'malignant'],
                ['code' => 'SUSP',   'display_name' => 'Suspicious, not diagnostic of carcinoma (further tests needed)', 'category' => 'other'],
                ['code' => 'BENIGN', 'display_name' => 'Benign tissue', 'category' => 'benign'],
                ['code' => 'NORMAL', 'display_name' => 'Normal tissue', 'category' => 'normal'],
                ['code' => 'NONDX',  'display_name' => 'Tissue not diagnostic', 'category' => 'other'],
            ],
        ],

        'brain' => [
            'catalog_codes' => ['brain'],
            'display_name'  => 'Brain',
            'engine_organ'  => 'Brain',
            'supported'     => true,
            'unsupported_reason' => null,
            'stains'        => ['H&E'],
            'outputs' => [
                ['code' => 'GBM',    'display_name' => 'Glioblastoma (diffuse glioma, CNS WHO grade 4)', 'category' => 'malignant'],
                ['code' => 'LGG',    'display_name' => 'Lower-grade diffuse glioma (CNS WHO grade 2-3)', 'category' => 'malignant'],
                ['code' => 'ASTRO',  'display_name' => 'Astrocytoma', 'category' => 'malignant'],
                ['code' => 'OLIGO',  'display_name' => 'Oligodendroglioma', 'category' => 'malignant'],
                ['code' => 'ODG',    'display_name' => 'Oligodendroglioma', 'category' => 'malignant'],
                ['code' => 'OA',     'display_name' => 'Oligoastrocytoma', 'category' => 'malignant'],
                ['code' => 'DA',     'display_name' => 'Diffuse astrocytoma', 'category' => 'malignant'],
                ['code' => 'AA',     'display_name' => 'Anaplastic astrocytoma', 'category' => 'malignant'],
                ['code' => 'AO',     'display_name' => 'Anaplastic oligodendroglioma', 'category' => 'malignant'],
                ['code' => 'PXA',    'display_name' => 'Pleomorphic xanthoastrocytoma', 'category' => 'malignant'],
                ['code' => 'MET',    'display_name' => 'Metastasis', 'category' => 'malignant'],
                ['code' => 'MEN',    'display_name' => 'Meningioma', 'category' => 'other'],
                ['code' => 'SUSP',   'display_name' => 'Suspicious, not diagnostic of a tumour (further tests needed)', 'category' => 'other'],
                ['code' => 'BENIGN', 'display_name' => 'Benign tissue', 'category' => 'benign'],
                ['code' => 'NORMAL', 'display_name' => 'Normal tissue', 'category' => 'normal'],
                ['code' => 'NONDX',  'display_name' => 'Tissue not diagnostic', 'category' => 'other'],
            ],
        ],

        // In the portal catalog, never run or scored here. Not merged with this
        // site's "Bowel": Model C analyses neither, so it stays its own entry and
        // unavailable for analysis until outputs are defined and a scored run
        // exists. Whether users see it is the portal admin's choice; its slides
        // are never sent here.
        'colon' => [
            'catalog_codes' => ['colon'],
            'display_name'  => 'Colon',
            'engine_organ'  => 'Colon',
            'supported'     => false,
            'unsupported_reason' => 'Model C has not been run or scored on colon slides, and no outputs are defined for colon.',
            'stains'        => [],
            'outputs'       => [],
        ],
    ],

    /*
    | Decided by the owner on 2026-12-16 (docs/portal/MODEL_C_CONTRACT.md, section 7),
    | so no longer open questions:
    |   - A sample is never analysed without its stain. A request with no stain
    |     is refused with 422 STAIN_REQUIRED and nothing is created; a portal
    |     run that reaches the job without one is refused too.
    |   - Organ visibility is the portal admin's choice: the portal admin may
    |     show or hide every organ of the Main Server catalog. An organ Model C
    |     does not analyse (supported: false, or not listed) may be shown to
    |     users, but its slides are never sent here.
    |   - Colon and Bowel: closed by the decision above. Model C analyses
    |     neither, so nothing is merged here: colon stays its own entry, not
    |     supported, and showing either is the portal admin's choice.
    */
    'open_questions' => [
        'NONDX (tissue not diagnostic) is reported as inconclusive, not as not_analyzed/poor_quality: the engine did read the slide. Confirm.',
        'Atypia (ADH, ALH, FEA), phyllodes, meningioma and SUSP are reported as suspicious. Confirm that the red band is wanted for them.',
        'A breast papillary answer (PAP) names a follow-up test but stays no_findings_in_scope (green). Confirm, or report it as inconclusive until that test is done.',
    ],
];
