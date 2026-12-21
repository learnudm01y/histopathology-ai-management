---
name: breast-type-atlas
description: Use on a breast H&E slide in this folder once the full views and survey crops show invasive carcinoma, before you zoom into the tumour to decide ductal (IDC), lobular (ILC) or mixed. View reference plates of labelled ductal and lobular carcinoma side by side first, then read your own tumour with them in mind.
---

# Breast: view the reference atlas before you zoom into the tumour for its type

This skill adds to the run's instructions; it replaces none of them. Their isolation rules, helpers, `result.json` format, calibration, and the four steps for ductal versus lobular type all still hold, and those four steps still decide the type. The atlas adds examples to compare with. It adds no new rule.

## What the atlas is

36 reference plates. Each plate shows one place of invasive ductal carcinoma on the **left** and one place of invasive lobular carcinoma on the **right**, from two patients of the same laboratory, both at the same scale as your own zoom crops (20x: 0.5 µm/px, 500 µm across; 40x: 0.25 µm/px, 250 µm across). The plates come from 12 laboratories and 24 patients; none of them is this slide's patient.

- Lobular side: the patient's pathology report states that the invasive tumour is E-cadherin negative.
- Ductal side: the report states invasive ductal carcinoma with no lobular, mixed or special-type features.
- Each place was checked to hold invasive tumour. It was not chosen to look typical of its type. Both columns vary, as the two types do. Do not take any one plate as the picture of its type.
- Stain colour and strength differ between laboratories and say nothing about the type. The two sides of a plate share a laboratory, so compare architecture and how the cells hold together, never colour.
- Plates 1-12 are the core set: together they show every patient once.

## The helper

`atlas` is run like the other helpers, with the same python path the instructions give for `zoom`, on `.`:

- `<python> tools/v2_tools.py atlas . 1-12` cuts plates 1 to 12 at 20x into `atlas/plate_NN_20x.jpg` and lists them. Numbers and ranges can be mixed: `atlas . 3 8 20-22`.
- Add ` --hi` at the end for the same plates at 40x (`atlas/plate_NN_40x.jpg`). Plates 3, 15 and 27 come from a laboratory that scanned at 20x, so their 40x plates are 20x; the plate says so.
- `<python> tools/v2_tools.py atlas . list` prints all 36 plates with what each side shows.
- Your own 40x: the zoom helper takes `--hi` at the end, the run's zoom command exactly as written followed by ` --hi`. It cuts the same place at 0.25 µm/px into `zoom/<tile>_<x>_<y>_40x.jpg`. A slide scanned at 20x has nothing finer; the helper's `mpp` says which you got.

The helper gives no plate until `result.json` holds your first impression (step 1 below).

## When

Use it in step 3 of the procedure: after the survey crops are read and their `tile_notes` written, and before you zoom into the invasive tumour to decide its type. Use it when the full views and survey crops show invasive carcinoma, or a tumour you suspect is invasive carcinoma. A benign reading or one with in-situ disease only does not use it.

## Steps

1. **Write your first impression.** Before any plate, Edit `result.json` to add:
   `"atlas": {"before": "<the type the views and survey crops suggest: IDC, ILC, MIXED, or another code>", "before_basis": "views and survey crops: true lumens in N of M invasive survey crops; lobular features: …"}`.
   This records where you start. It binds nothing: the type is decided later, on your own zooms. Leave these two fields as written; the record is only useful unchanged.
2. **View the core plates.** Cut plates 1-12 at 20x and view all twelve, six at a time. Across them, see what separates the two columns at this scale: true lumens, the edge of a nest, how far apart neighbouring cells sit, cords one or two cells wide, single files and scattered single cells. See also what the columns share: both hold solid areas, large nuclei and retraction spaces.
3. **Zoom into your own tumour.** Now follow the four steps for the type: zoom into at least three separate areas of invasive tumour, away from ducts and lobules (survey crops that show invasive tumour count among them), and write a `tile_notes` entry for each zoom. As you read each zoom, ask which column of the plates it resembles in:
   - true lumens;
   - how the cells hold together: shared straight borders and a smooth nest edge, or loose cells with gaps between them;
   - single files and scattered single cells.
4. **Look at the cells.** Cut the 40x plates of at least three plates you choose (`--hi`) and view them: plates that look most like your own areas, or whose 20x left the comparison open. Zoom at 40x into at least one of your own invasive areas and compare it with them, for cohesion and for intracytoplasmic lumina. You may run `atlas . list` and cut more plates (13-36) at either scale.
5. **Decide by the four steps, on your own zooms.** The plates show you what a lumen, a cohesive nest and a discohesive cord look like at this scale, in both types. They never decide by resemblance alone, and nuclear size and colour are not the type. Your first impression does not count as evidence: decide on what your own zooms show. The confidence rules of the instructions still apply.
6. **Record the comparison.** Complete the block:
   `"atlas": {"before": "…", "before_basis": "…", "plates": "1-12 (20x); 3 8 11 (40x)", "after": "<your diagnosis_code>", "comparison": "under 60 words: which column each of your invasive zoom areas resembled and on what feature; how this differs from your first impression, if it does"}`.

When the answer is IDC, ILC or MIXED, the validate helper checks this block. The core plates must have been cut, and `after` must equal `diagnosis_code`.
