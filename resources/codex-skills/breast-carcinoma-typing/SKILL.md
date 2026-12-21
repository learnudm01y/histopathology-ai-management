---
name: breast-carcinoma-typing
description: Use on every breast H&E slide read in this folder, before giving any benign code and before naming the type of an invasive breast carcinoma (IDC, ILC, MIXED). Adds 40x crops, a fixed record for each tumour area, a weighing of ductal against lobular evidence, and a guard against calling a cellular lesion benign when it cannot be assessed.
---

# Breast carcinoma: find it, then type it

This skill adds to the run's instructions; it replaces none of them. Their isolation rules, helpers, `result.json` format, calibration and the 0.65 minimum for a carcinoma code all still hold. Where this skill and the run's "Ductal (IDC) versus lobular (ILC) type" steps differ, follow this skill.

Why it exists: the type of a breast carcinoma is decided cell by cell, and the errors made on this task came from deciding it at 20x. Solid and alveolar lobular carcinoma reads as "cohesive nests" at 20x. Benign ductules caught inside the tumour read as "true lumens". A cellular papillary lesion in poorly preserved tissue was called benign. The steps below make you look at 40x, write down what each area shows before deciding, and weigh both types.

## The 40x crop

The zoom helper takes `--hi` at the end: the run's zoom command, exactly as written in its instructions, followed by ` --hi`. It cuts the same place at 0.25 µm/px (a 40x objective, 250 µm across) into `zoom/<tile>_<x>_<y>_40x.jpg`. A slide scanned at 20x has nothing finer: the crop then comes at the slide's own resolution, and the helper's `mpp` says which you got. Judge cells as closely as that resolution allows, and say so in line 5 when it limited the type. Use it for cell borders, the spaces between cells, intracytoplasmic lumina, mucin dots, nuclei and myoepithelial cells. Use the plain zoom (20x, 500 µm across) for architecture. Several zooms may be joined with `&&`, as usual.

## Step 1 — Do not miss the carcinoma

Before giving PAP, UDH, FCC, FA, SA, BENIGN, NORMAL or NONDX on a slide that holds a cellular epithelial lesion:

1. Cut 20x zooms of at least six of the most cellular foci. At least two of them must be at the lesion's edge, where it meets stroma or fat. Cut a 40x crop of the three most atypical foci.
2. A papillary, solid or crowded lesion is benign only when those images show a myoepithelial layer (along the fronds and around the periphery) and a mixed, streaming population of cells.
3. If the myoepithelial layer cannot be seen (crush, freezing artefact, cautery, detached cells), or the cells are monotonous, the lesion cannot be called benign. Give SUSP. Put the leading malignant differential in `diagnosis` (papillary DCIS, encapsulated or solid papillary carcinoma, invasive carcinoma). Name p63, SMMHC or calponin, and CK5/6 in line 5.
4. A result that says artefact limits the assessment cannot also give a benign code above 0.60. The two contradict each other.

The guard the other way still holds: crush, fragments and compressed benign ducts are not carcinoma (see the run's instructions).

## Step 2 — Choose the invasive areas

When invasive carcinoma is present, choose at least eight areas of invasive tumour, spread over every tissue piece that holds tumour:

- at least three at the invasive front, where tumour lies in fat or loose stroma;
- at least three in the most solid or cellular parts;
- the rest on other tiles.

No area may sit inside a duct, a lobule or anything you call in situ, on a fold, or on a tile edge. Survey crops that fall on invasive tumour count as areas. For each area, cut a 20x zoom and a 40x crop of the same centre.

## Step 3 — Record each area before deciding

As soon as you have read an area's two images, add a `tile_notes` entry for its tile in this form (one line, under 40 words):

`T<k> 40x: lumens <n> | ICL <n> | files <none/few/many> | inside <cohesive/loose> | nuclei <small-uniform/plasmacytoid/pleomorphic> | stroma <desmoplastic/scant> | call <D/L/?>`

- **lumens** counts verified true lumens only, judged on the 40x crop. A verified lumen is a space between cells, ringed by at least four tumour cells with the tumour's own cytology, with their nuclei towards the outside and apical cytoplasm facing the space. It has no myoepithelial or basal layer around it: a ring that has one is a benign ductule or acinus caught in the tumour, not a lumen. It is not inside a duct or lobule.
- **ICL** counts intracytoplasmic lumina: a clear space inside one cell that pushes the nucleus into a crescent, often with a central pink dot. Retraction clefts and gaps between loose cells are neither lumens nor ICL.
- **inside** is judged between the cells at 40x, never from the nest's outline. Cohesive: neighbouring cells meet along straight shared borders, and the nuclei crowd, overlap and mould. Loose: round cells each with their own outline and small gaps between them, nuclei evenly spaced and not touching. A smooth outer edge says nothing about the type.
- **call**: D when verified lumens, or cohesive cells with shared borders, dominate the area. L when loose cells, single files, ICL or targetoid growth dominate it and it has no verified lumen. ? when the images cannot show it (crush, too little tumour).
- A few single files or vacuolated cells at the edge of cohesive nests do not make an area L: both occur in ductal carcinoma. Solid sheets of large plasmacytoid cells with shared borders are D.

## Step 4 — The in-situ component

Name the in-situ lesions on the slide.

- LCIS (lobules expanded by uniform, loosely cohesive cells; pagetoid spread into ducts) adds one point to the lobular side.
- Ductal-type DCIS (rigid cribriform or micropapillary spaces, comedo necrosis) adds one point to the ductal side.

Either is one point of evidence, never the decision: each occurs beside the other type.

## Step 5 — Weigh, then decide

Count the D, L and ? areas, and add the in-situ point to its side. "Decided areas" are D plus L.

- **IDC** when D leads L by at least two and verified lumens are present in at least two areas, or when D is at least three quarters of the decided areas.
- **ILC** when L leads D by at least two and verified lumens are present in at most one area, or when L is at least three quarters of the decided areas.
- **MIXED** when D and L are each at least a quarter of the decided areas, and each pattern is seen in at least two separate areas.
- **Otherwise the type is open** (a close count, or many ?). Give the side with more areas at a confidence of at most 0.70. Write "type open" in line 5 and name E-cadherin.

Line 2 of the summary states the count: "areas D <n> / L <m> / ? <k> of <N> at 40x; verified lumens in <a> areas; in situ: LCIS, DCIS or none", followed by the features that decided it.

## Step 6 — Test the opposite before writing

Take the two areas that most support the type you did not choose and read their 40x crops again; they are still in `zoom/`. If either changes its call, update its note and the count. Write the diagnosis from the notes and the count, never from memory of images read early.

## Never

- Never decide the type on views or contact sheets.
- Never count a lumen seen only at 20x.
- Never let one area, one feature, the most solid parts alone or the invasive front alone decide the type.
