"""Static source-DOM receipt inspection, not a browser or device test.

WeasyPrint is paged media, so width rules are selected explicitly and HTML details
visibility is emulated. Actual native download, touch, scrolling and PDF preview
must still be checked on the target Android/iOS browser.
"""
from pathlib import Path
import argparse, json, re
from lxml import html as lh
import tinycss2, fitz
from weasyprint import HTML, CSS
p = argparse.ArgumentParser()
p.add_argument('snapshots'); p.add_argument('output')
a = p.parse_args()
source, output = Path(a.snapshots), Path(a.output)
output.mkdir(parents=True, exist_ok=True)
selected = ['customer-receipt-ready-390', 'customer-receipt-ready-820', 'customer-receipt-preview-390', 'customer-receipt-entry-390', 'customer-receipt-unavailable-390']

def media(css, width, height):
    out = []
    for rule in tinycss2.parse_stylesheet(css, skip_whitespace=False, skip_comments=True):
        if rule.type == 'at-rule' and rule.lower_at_keyword == 'media':
            query = tinycss2.serialize(rule.prelude).strip(); allowed = False
            for part in query.split(','):
                matched = 'print' not in part
                for mode, axis, value in re.findall(r'(max|min)-(width|height)\s*:\s*(\d+)px', part):
                    size = width if axis == 'width' else height
                    matched = matched and (size <= int(value) if mode == 'max' else size >= int(value))
                allowed = allowed or matched
            if allowed:
                out.append(media(tinycss2.serialize(rule.content), width, height))
        else:
            out.append(tinycss2.serialize([rule]))
    return ''.join(out)

results = []
for name in selected:
    width = int(name.rsplit('-', 1)[1]); height = 2600 if 'preview' in name else 1400
    doc = lh.fromstring((source / (name + '.html')).read_text())
    for tag in doc.xpath('//style'):
        tag.text = media(tag.text or '', width, height)
    extra = f'@page{{size:{width}px {height}px;margin:0}} html,body{{width:{width}px;margin:0}} body{{font-family:DejaVu Sans,sans-serif}}'
    extra += 'dialog:not([open]){display:none} details:not([open])>:not(summary){display:none} .customer-receipt{margin-left:auto;margin-right:auto}'
    # The receipt download status text is real shipped DOM; no layout is substituted.
    pdf = output / (name + '.pdf')
    HTML(string=lh.tostring(doc, encoding='unicode'), media_type='screen', base_url=str(source)).write_pdf(pdf, stylesheets=[CSS(string=extra)])
    document = fitz.open(pdf)
    document[0].get_pixmap(matrix=fitz.Matrix(1.4, 1.4)).save(output / (name + '.png'))
    results.append({'name': name, 'width': width, 'pages': len(document), 'scope': 'Static source DOM/CSS inspection, width media and details visibility selected explicitly. No native browser or physical device claim.'})
    print(name, len(document), flush=True)
(output / 'receipt-static-layout-results.json').write_text(json.dumps({'scope': 'WeasyPrint static inspection only; camera scan, native anchor download, OS save/share, touch and scrolling remain target-browser checks.', 'views': results}, indent=2) + '\n')
