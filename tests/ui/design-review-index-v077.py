"""Build an index and contact sheets for existing offline QA renders.

This creates review artifacts, not new application or browser screenshots.
Contact sheets show the top inspection viewport only. PDFs retain all pages.
Run after design-snapshots-v077.cjs and render-design-v074.py:
    python tests/ui/design-review-index-v077.py docs/qa/v0.7.7
"""
from pathlib import Path
import argparse
import html
import json
import math

from PIL import Image, ImageDraw, ImageFont

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('review', type=Path)
args = parser.parse_args()
root = args.review
source = json.loads((root / 'snapshots/manifest.json').read_text())
render = json.loads((root / 'static-visuals/manifest.json').read_text())
renders = {(item['name'], item['width']): item for item in render['renders']}


def font(size):
    for name in ['DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf']:
        try:
            return ImageFont.truetype(name, size)
        except OSError:
            pass
    return ImageFont.load_default(size=size)


for width, columns, thumb_width in [(1440, 4, 330), (900, 4, 270), (390, 4, 195)]:
    viewport_height = 900 if width > 900 else 844
    thumb_height = round(viewport_height * thumb_width / width)
    cell_width, cell_height = thumb_width + 24, thumb_height + 55
    sheet = Image.new('RGB', (columns * cell_width + 24, math.ceil(len(source['snapshots']) / columns) * cell_height + 100), '#f4f2ec')
    draw = ImageDraw.Draw(sheet)
    draw.text((18, 14), f'EC-IPOMS v0.7.7 — {width}px static document previews', fill='#252522', font=font(20))
    draw.text((18, 44), 'Synthetic data. Top viewport only. Not Chromium or device screenshots.', fill='#62615b', font=font(13))
    for index, entry in enumerate(source['snapshots']):
        name = Path(entry['file']).stem
        item = renders[name, width]
        png = Image.open(root / 'static-visuals' / item['png_first_page']).convert('RGB')
        thumbnail = png.crop((0, 0, width, min(viewport_height, png.height))).resize((thumb_width, thumb_height), Image.Resampling.LANCZOS)
        x, y = 12 + index % columns * cell_width, 86 + index // columns * cell_height
        draw.rectangle((x, y, x + thumb_width + 1, y + thumb_height + 1), fill='white', outline='#d8d5cc')
        sheet.paste(thumbnail, (x + 1, y + 1))
        draw.text((x, y + thumb_height + 8), name, fill='#252522', font=font(11))
    sheet.save(root / f'contact-sheet-{width}.png')

cards = []
for entry in source['snapshots']:
    name = Path(entry['file']).stem
    links = []
    for width in [1440, 900, 390]:
        item = renders[name, width]
        links.append(f'<a href="static-visuals/{html.escape(item["png_first_page"])}">{width}px image</a> <a href="static-visuals/{html.escape(item["pdf"])}">PDF ({item["pages"]} page(s))</a>')
    cards.append(f'<article><h2>{html.escape(entry["title"])}</h2><a class="preview" href="snapshots/{html.escape(entry["file"])}"><img loading="lazy" src="static-visuals/{name}-1440.png" alt="Static document preview: {html.escape(entry["title"])}"></a><p><a href="snapshots/{html.escape(entry["file"])}">Open inert HTML snapshot</a></p><p>{"<br>".join(links)}</p></article>')
(root / 'index.html').write_text('''<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>EC-IPOMS v0.7.7 design review</title><style>
*{box-sizing:border-box}body{margin:0;font:15px/1.5 Arial,sans-serif;color:#252522;background:#f4f2ec}main{max-width:1280px;margin:auto;padding:28px}h1{margin:0 0 12px;font-size:28px}h2{font-size:17px;margin:0 0 14px}a{color:#8a3028;text-underline-offset:3px}.notice{padding:16px;background:#fff5df;border-left:3px solid #805513}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:18px}article{padding:18px;background:#fff;border:1px solid #d8d5cc;border-radius:4px}.preview{display:block;height:220px;overflow:hidden;border:1px solid #d8d5cc}.preview img{display:block;width:100%;height:auto}article p{font-size:13px}nav{display:flex;flex-wrap:wrap;gap:18px;margin:20px 0}
</style></head><body><main><h1>EC-IPOMS v0.7.7 design review</h1><p>37 synthetic application states, rendered at 1440, 900 and 390 pixels.</p><p class="notice">These are WeasyPrint document approximations of the actual captured DOM and six stylesheets. Native browser layout, overflow, scrolling, modal top layers, file inputs, tabs and touch behavior are not verified. See README.md and manifests for methods and limitations.</p><nav><a href="README.md">Review record</a><a href="contact-sheet-1440.png">Desktop contact sheet</a><a href="contact-sheet-900.png">Tablet contact sheet</a><a href="contact-sheet-390.png">Mobile contact sheet</a><a href="browser-layout/manifest.json">Native browser status</a></nav><div class="grid">''' + ''.join(cards) + '</div></main></body></html>\n')
print(json.dumps({'states': len(source['snapshots']), 'contact_sheets': 3, 'index': str(root / 'index.html')}))
