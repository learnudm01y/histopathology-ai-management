---
name: breast-benign-guard
description: Use on every breast H&E slide read in this folder, before giving a benign or non-diagnostic code (PAP, UDH, FCC, FA, SA, BENIGN, NORMAL, NONDX) on a slide that holds a cellular epithelial lesion. Adds 40x crops and a guard against calling a cellular lesion benign when its myoepithelial layer cannot be seen.
---

# Breast: a cellular lesion is benign only when the images show it

This skill adds to the run's instructions; it replaces none of them. Their isolation rules, helpers, `result.json` format, calibration and the 0.65 minimum for a carcinoma code all still hold. It covers one decision only: whether a cellular epithelial lesion may be called benign. It does not change how a carcinoma is typed.

Why it exists: a cellular papillary lesion in poorly preserved tissue was called benign, and the slide held carcinoma. Benign papillary, solid and crowded lesions keep a myoepithelial layer and a mixed population of cells; when the images cannot show that, the lesion has not been shown to be benign.

## The 40x crop

The zoom helper takes `--hi` at the end: the run's zoom command, exactly as written in its instructions, followed by ` --hi`. It cuts the same place at 0.25 µm/px (a 40x objective, 250 µm across) into `zoom/<tile>_<x>_<y>_40x.jpg`. A slide scanned at 20x has nothing finer: the crop then comes at the slide's own resolution, and the helper's `mpp` says which you got. Use it for myoepithelial cells, nuclei and the spaces between cells. Use the plain zoom (20x, 500 µm across) for architecture. Several zooms may be joined with `&&`, as usual.

## Do not miss the carcinoma

Before giving PAP, UDH, FCC, FA, SA, BENIGN, NORMAL or NONDX on a slide that holds a cellular epithelial lesion:

1. Cut 20x zooms of at least six of the most cellular foci. At least two of them must be at the lesion's edge, where it meets stroma or fat. Cut a 40x crop of the three most atypical foci.
2. A papillary, solid or crowded lesion is benign only when those images show a myoepithelial layer (along the fronds and around the periphery) and a mixed, streaming population of cells.
3. If the myoepithelial layer cannot be seen (crush, freezing artefact, cautery, detached cells), or the cells are monotonous, the lesion cannot be called benign. Give SUSP. Put the leading malignant differential in `diagnosis` (papillary DCIS, encapsulated or solid papillary carcinoma, invasive carcinoma). Name p63, SMMHC or calponin, and CK5/6 in line 5.
4. A result that says artefact limits the assessment cannot also give a benign code above 0.60. The two contradict each other.

The guard the other way still holds: crush, fragments and compressed benign ducts are not carcinoma (see the run's instructions). A lesion whose images do show the myoepithelial layer and a mixed population, such as a fibroadenoma, sclerosing adenosis, usual ductal hyperplasia or a papilloma with its myoepithelium seen, is called benign as usual. A slide with no cellular epithelial lesion (normal breast, fat, fibrous stroma) is not touched by this skill.
