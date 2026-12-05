"""Static layout review of the synthetic snapshots created by direct-cancellation.cjs."""
from pathlib import Path
import json, os, re, sys
if os.environ.get('ECIPOMS_PYTHON_DEPS'):
    sys.path.insert(0, os.environ['ECIPOMS_PYTHON_DEPS'])
from lxml import html as lh
import tinycss2, fitz
from weasyprint import HTML, CSS

root = Path(os.environ.get('ECIPOMS_SOURCE', Path(__file__).resolve().parents[2]))
qa = Path(os.environ.get('ECIPOMS_QA', root / 'tests/ui/direct-cancellation-preview'))

def media(css, width, height):
    result = []
    for rule in tinycss2.parse_stylesheet(css, skip_whitespace=False, skip_comments=True):
        if rule.type == 'at-rule' and rule.lower_at_keyword == 'media':
            query = tinycss2.serialize(rule.prelude).strip()
            allowed = False
            for part in query.split(','):
                matches = 'print' not in part
                for mode, axis, value in re.findall(r'(max|min)-(width|height)\s*:\s*(\d+)px', part):
                    size = width if axis == 'width' else height
                    matches = matches and (size <= int(value) if mode == 'max' else size >= int(value))
                allowed = allowed or matches
            if allowed:
                result.append(media(tinycss2.serialize(rule.content), width, height))
        else:
            result.append(tinycss2.serialize([rule]))
    return ''.join(result)

results = []
for name, width, height in [('cancel-unpaid-order',800,900), ('cancel-unpaid-order',390,1000),
                            ('resolved-cancellation-request',1000,1000), ('resolved-cancellation-request',390,1300)]:
    source = qa / (name + '.html')
    document = lh.fromstring(source.read_text())
    for tag in document.xpath('//style'):
        tag.text = media(tag.text or '', width, height)
    modal = document.xpath('//dialog[@open]')
    selected = modal[0] if modal else document.xpath('//*[@id="content"]')[0]
    selected.getparent().remove(selected)
    body = document.xpath('//body')[0]
    for child in list(body):
        body.remove(child)
    body.append(selected)
    styles = f'@page{{size:{width}px {height}px;margin:0}} html,body{{width:{width}px;margin:0}} body{{font-family:DejaVu Sans,sans-serif}}'
    styles += 'dialog[open]{display:block;position:relative;inset:auto;transform:none;margin:24px auto;max-height:none;overflow:visible}.modal-head,.modal-actions{position:relative}dialog:not([open]){display:none}'
    pdf = qa / f'{name}-{width}.pdf'
    HTML(string=lh.tostring(document, encoding='unicode'), base_url=str(qa), media_type='screen').write_pdf(pdf, stylesheets=[CSS(string=styles)])
    rendered = fitz.open(pdf)
    for number, page in enumerate(rendered):
        page.get_pixmap(matrix=fitz.Matrix(1,1)).save(qa / f'{name}-{width}-{number+1}.png')
    results.append({'view':name, 'width':width, 'pages':len(rendered), 'isolated':'open modal' if modal else 'saved order content'})
    print(name, width, len(rendered), flush=True)

(qa/'render-results.json').write_text(json.dumps({'scope':'Static WeasyPrint rendering of actual app.js synthetic DOM/CSS. Responsive media rules selected; open modal or saved order content isolated. Not native browser, focus, scroll, keyboard, network or physical-device testing.', 'views':results},indent=2)+'\n')
