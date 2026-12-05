"""Render synthetic static DOM snapshots with WeasyPrint, never a browser.

Run: PYTHONPATH=/path/to/python-deps python tests/ui/render-design-v074.py
     /path/to/snapshots /path/to/static-visuals

Width/pointer media queries are selected explicitly. The output is a document
approximation of current DOM/CSS, not a browser/device or scrolling test.
"""
from pathlib import Path
import argparse
import hashlib
import json
import logging
import re
from datetime import datetime, timezone

import fitz
from lxml import html as lh
import tinycss2
from weasyprint import HTML
from weasyprint.urls import URLFetcher
import weasyprint

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('snapshots', type=Path)
parser.add_argument('output', type=Path)
parser.add_argument('--widths', default='1440,390')
parser.add_argument('--views', default='')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)
requested = set(filter(None, args.views.split(',')))
widths = [int(value) for value in args.widths.split(',')]
source_manifest = json.loads((args.snapshots / 'manifest.json').read_text())
results, media_decisions, blocked_resources = [], {}, []


def sha(data):
    return hashlib.sha256(data).hexdigest()


class WarningCapture(logging.Handler):
    def __init__(self):
        super().__init__(logging.WARNING)
        self.messages = []

    def emit(self, record):
        self.messages.append(record.getMessage())


warnings = WarningCapture()
logger = logging.getLogger('weasyprint')
logger.handlers = [warnings]
logger.propagate = False


class DataOnlyFetcher(URLFetcher):
    def __init__(self):
        super().__init__(allowed_protocols={'data'}, allow_redirects=False)

    def fetch(self, url, headers=None):
        if not str(url).startswith('data:'):
            blocked_resources.append(str(url))
            raise ValueError('External and filesystem resource fetching is disabled.')
        return super().fetch(url, headers)


local_data_only = DataOnlyFetcher()


def media_matches(query, width, height, coarse):
    """Evaluate only features actually used by the six current stylesheets."""
    any_match = False
    for part in query.lower().split(','):
        if re.search(r'\bprint\b', part):
            continue
        match = True
        remaining = part
        for mode, axis, raw in re.findall(r'\((max|min)-(width|height)\s*:\s*([\d.]+)px\)', part):
            value, limit = width if axis == 'width' else height, float(raw)
            match = match and (value <= limit if mode == 'max' else value >= limit)
        remaining = re.sub(r'\((?:max|min)-(?:width|height)\s*:\s*[\d.]+px\)', '', remaining)
        for pointer in re.findall(r'\(pointer\s*:\s*(coarse|fine|none)\)', part):
            match = match and pointer == ('coarse' if coarse else 'fine')
        remaining = re.sub(r'\(pointer\s*:\s*(?:coarse|fine|none)\)', '', remaining)
        for preference in re.findall(r'\(prefers-reduced-motion\s*:\s*(reduce|no-preference)\)', part):
            match = match and preference == 'no-preference'
        remaining = re.sub(r'\(prefers-reduced-motion\s*:\s*(?:reduce|no-preference)\)', '', remaining)
        for colors in re.findall(r'\(forced-colors\s*:\s*(active|none)\)', part):
            match = match and colors == 'none'
        remaining = re.sub(r'\(forced-colors\s*:\s*(?:active|none)\)', '', remaining)
        remaining = re.sub(r'\b(?:screen|all|only|and)\b', '', remaining).strip()
        if remaining:
            raise ValueError('Unsupported media condition: ' + query)
        any_match = any_match or match
    media_decisions.setdefault(str(width), {})[query] = any_match
    return any_match


def select_media(css, width, height, coarse):
    output = []
    for rule in tinycss2.parse_stylesheet(css, skip_whitespace=False, skip_comments=True):
        if rule.type == 'error':
            raise ValueError('CSS parse error: ' + str(rule))
        if rule.type == 'at-rule' and rule.lower_at_keyword == 'media':
            query = tinycss2.serialize(rule.prelude).strip()
            if media_matches(query, width, height, coarse):
                output.append(select_media(tinycss2.serialize(rule.content), width, height, coarse))
        else:
            output.append(tinycss2.serialize([rule]))
    # Paged rendering has no viewport. Resolve these lengths using the chosen
    # inspection viewport, not the taller PDF sheet used to inspect content.
    value = ''.join(output)
    return re.sub(r'(-?(?:\d*\.)?\d+)(dvh|svh|vh|dvw|svw|vw)\b',
                  lambda match: f'{float(match.group(1)) * (height if match.group(2).endswith("vh") else width) / 100:g}px', value)


for entry in source_manifest['snapshots']:
    name = Path(entry['file']).stem
    if requested and name not in requested:
        continue
    source = args.snapshots / entry['file']
    source_bytes = source.read_bytes()
    if sha(source_bytes) != entry['sha256']:
        raise ValueError('Snapshot hash does not match manifest: ' + entry['file'])
    for width in widths:
        viewport_height = 900 if width > 900 else 844
        page_height = 2400 if width > 900 else 3200
        coarse = width <= 900
        document = lh.fromstring(source_bytes)
        for style in document.xpath('//style'):
            style.text = select_media(style.text or '', width, viewport_height, coarse)
        for closed in document.xpath('//details[not(@open)]'):
            for child in list(closed):
                if child.tag != 'summary':
                    closed.remove(child)
        for closed in document.xpath('//dialog[not(@open)]'):
            closed.getparent().remove(closed)
        # Browser HTML semantics never paint these; the document renderer may.
        for hidden_input in document.xpath('//input[translate(@type,"HIDDEN","hidden")="hidden"]'):
            hidden_input.getparent().remove(hidden_input)
        open_dialogs = document.xpath('//dialog[@open]')
        isolated = bool(open_dialogs)
        if isolated:
            dialog, body = open_dialogs[-1], document.xpath('//body')[0]
            dialog.getparent().remove(dialog)
            for child in list(body):
                body.remove(child)
            body.append(dialog)
        extra = f'@page{{size:{width}px {page_height}px;margin:0}} html,body{{width:{width}px;margin:0}}'
        extra += '.sidebar{position:relative;height:auto;max-height:none}.sidebar nav{overflow:visible}'
        extra += '.topbar,.modal-head,.modal-actions,.cart-footer{position:relative}'
        extra += '.mobile-cart-bar{position:relative;bottom:auto;left:auto;right:auto}'
        extra += '.table-wrap,.inv-table-wrap,.reports-table-wrap{overflow:hidden}'
        if width <= 900:
            extra += '.sidebar:not(.open){display:none}'
        if isolated:
            dialog_width = min(660, width - (20 if width <= 600 else 32))
            extra += f'dialog[open]{{display:block;position:relative;inset:auto;transform:none;width:{dialog_width}px;margin:24px auto;max-height:none;overflow:visible}}'
        target = name + '-' + str(width)
        warnings.messages = []
        pdf = args.output / (target + '.pdf')
        # Keep inspection substitutions as the final author style. A user
        # stylesheet would lose to the application's normal author declarations.
        override = lh.Element('style')
        override.set('data-offline-renderer', 'document-only-substitutions')
        override.text = extra
        document.xpath('//head')[0].append(override)
        html = lh.tostring(document, encoding='unicode')
        rendered = HTML(string=html, media_type='screen', url_fetcher=local_data_only).render()
        rendered.write_pdf(pdf)
        pdf_document = fitz.open(pdf)
        # 96 dpi maps the selected CSS viewport width to the PNG width.
        png = args.output / (target + '.png')
        pdf_document[0].get_pixmap(matrix=fitz.Matrix(4 / 3, 4 / 3)).save(png)
        result = {'name': name, 'width': width, 'viewport_height': viewport_height,
                  'pointer': 'coarse' if coarse else 'fine', 'pdf': pdf.name,
                  'png_first_page': png.name, 'pages': len(pdf_document),
                  'open_dialog_isolated': isolated, 'snapshot_sha256': sha(source_bytes),
                  'pdf_sha256': sha(pdf.read_bytes()), 'warnings': sorted(set(warnings.messages))}
        results.append(result)
        pdf_document.close()
        print(target, result['pages'], 'pages', len(result['warnings']), 'renderer warnings', flush=True)

manifest = {
    'generated_at': datetime.now(timezone.utc).isoformat(), 'renderer': 'WeasyPrint ' + weasyprint.__version__,
    'scope': 'Offline document rendering of actual static app DOM and embedded CSS. No browser, app connection, external fetch, live data or device test.',
    'snapshot_manifest_sha256': sha((args.snapshots / 'manifest.json').read_bytes()),
    'source_sha256': source_manifest['source_sha256'], 'media_conditions': media_decisions,
    'blocked_resources': blocked_resources, 'renders': results,
    'caveats': [
        'Screen width/height and pointer conditions are explicitly selected; print styles are excluded. Forced colors and reduced motion are not selected.',
        'Viewport units resolve against 1440x900 or 390x844 inspection viewports. PDF sheets are taller to expose content for review.',
        'Closed details bodies and closed dialogs are removed; the last actual open dialog is isolated from the app shell. Native top-layer placement and backdrop are not reproduced.',
        'Nonvisual input[type=hidden] elements are removed to preserve browser HTML semantics; WeasyPrint can otherwise paint them as text inputs.',
        'Sticky/fixed navigation, modal edges and mobile cart bar become normal document flow. This does not verify scrolling, focus, touch or fixed overlays.',
        'Scrollable table containers are clipped in the PDF; horizontal scrolling is not available. A clipped wide mobile table alone is not evidence of a browser defect.',
        'Native form appearance, font substitution, CSS Grid/Flexbox, CSS math functions, shadows and text wrapping may differ from browsers. Exact unsupported declaration warnings are retained per render.',
        'Only the first PDF page is rasterized; the PDF retains all generated pages.'
    ]
}
(args.output / 'manifest.json').write_text(json.dumps(manifest, indent=2) + '\n')
print(json.dumps({'renders': len(results), 'output': str(args.output), 'blocked_resources': len(blocked_resources)}))
