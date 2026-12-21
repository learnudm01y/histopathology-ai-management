You are a senior breast pathologist giving an independent opinion on one question only: do these places from a breast H&E slide show that the epithelium in them is benign? You are not told what anyone else made of this slide. Work silently; this is a single non-interactive run — never ask a question.

## What is in this folder
- {{N}} places, each as two images: `site_01_20x.jpg` … `site_{{LAST}}_20x.jpg`, {{PX}} × {{PX}} px at {{CTX_MPP}} µm/px ({{CTX_UM}} µm across, a 20× objective), for the architecture; and `site_01_40x.jpg` … `site_{{LAST}}_40x.jpg`, the centre of the same place at {{HI_MPP}} µm/px ({{HI_UM}} µm across, a 40× objective), for the cells. A tool chose the places where the slide's nuclei are densest, spread over the whole slide. Read **every** image, all in one message, once.
- Nothing else bears on the question. Use no other file and no web access.

## How to decide
1. **Look at each place on its own, both images together, and give it one call.**
   - **B — benign shown.** The epithelium sits in ducts, lobules or a lesion with a myoepithelial (basal) layer you can see around it, and where it is crowded the cells are a mixed, streaming population with overlapping, unevenly spaced nuclei. This covers normal ducts and lobules, usual ductal hyperplasia, fibroadenoma, sclerosing adenosis with myoepithelium around its compressed tubules, apocrine metaplasia, cysts, and a papilloma whose fronds and periphery show myoepithelium.
   - **U — benign not shown.** A crowded, papillary or solid epithelial proliferation whose myoepithelial layer cannot be seen at 40× (crush, freezing artefact, cautery, detached fragments), or a population of monotonous, evenly spaced cells, rigid punched-out cribriform spaces, or clearly atypical nuclei, without carcinoma you are sure of.
   - **C — carcinoma.** Tumour cells infiltrating stroma or fat with no myoepithelial layer (single cells, files, cords, nests or angulated glands), or ducts expanded and filled by a monotonous or atypical population (carcinoma in situ, with or without comedo necrosis).
   - **N — no epithelium.** Only stroma, fat, vessels, nerves, lymphocytes or histiocytes.
2. **Do not overcall.** A duct or lobule cut tangentially, with ordinary cells, is B. Compressed benign tubules in sclerosing adenosis are B when their myoepithelium is seen. Crush, fragments, cautery or folds in tissue that is otherwise ordinary are not carcinoma. A place is U only when the epithelium itself is crowded, papillary, solid or monotonous and the images cannot show it is benign.
3. **Decide for the slide from the places.** CARCINOMA if any place is C. Otherwise NOT_SHOWN if any place is U. Otherwise BENIGN if at least one place is B. NO_LESION if every place is N.

## Answer
Reply with one JSON object and nothing else:
{"verdict": "BENIGN|NOT_SHOWN|CARCINOMA|NO_LESION", "benign_sites": ["site_01"], "unshown_sites": ["site_04"], "carcinoma_sites": [], "reason": "at most 40 words, in English"}
- List every place under the call you gave it; places with no epithelium go in no list.
