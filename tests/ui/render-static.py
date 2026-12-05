"""Inspect saved source DOM layouts with WeasyPrint, not a browser/device test.
Width media queries are explicitly selected because WeasyPrint is paged media.
Scrolling, viewport units, focus, native dialogs and touch still require target-browser checks.
"""
from pathlib import Path
import argparse, json, re
from lxml import html as lh
import tinycss2, fitz
from weasyprint import HTML, CSS
p=argparse.ArgumentParser();p.add_argument('snapshots');p.add_argument('output');a=p.parse_args()
source=Path(a.snapshots);output=Path(a.output);output.mkdir(parents=True,exist_ok=True)
selected=['pos-pitcher-1200','sessions-1200','sessions-820','register-diners-390','named-refill-390','lead-new-inventory-390','discount-dialog-1200','invoice-1200','billing-1200','lead-inventory-390','tablet-access-1200','defense-setup-1200','sales-report-1200','kitchen-1200']
results=[]
def media(css,width,height):
 out=[]
 for rule in tinycss2.parse_stylesheet(css,skip_whitespace=False,skip_comments=True):
  if rule.type=='at-rule' and rule.lower_at_keyword=='media':
   query=tinycss2.serialize(rule.prelude).strip();ok=False
   for part in query.split(','):
    match=True
    if 'print' in part:match=False
    for mode,axis,value in re.findall(r'(max|min)-(width|height)\s*:\s*(\d+)px',part):
     size=width if axis=='width' else height
     match=match and (size<=int(value) if mode=='max' else size>=int(value))
    ok=ok or match
   if ok:out.append(media(tinycss2.serialize(rule.content),width,height))
  else:out.append(tinycss2.serialize([rule]))
 return ''.join(out)
for name in selected:
 width=int(name.rsplit('-',1)[1]);height=2200 if width>600 else 2600
 doc=lh.fromstring((source/(name+'.html')).read_text())
 for tag in doc.xpath('//style'):tag.text=media(tag.text or '',width,height)
 isdialog=bool(doc.xpath('//dialog[@open]'))
 extra=f'@page{{size:{width}px {height}px;margin:0}} html,body{{width:{width}px;margin:0}} body{{font-family:DejaVu Sans,sans-serif}}'
 # Paged-media capture cannot display the native top layer. Isolate the actual open dialog markup for a readable form inspection.
 if isdialog:
  dlg=doc.xpath('//dialog[@open]')[0];body=doc.xpath('//body')[0]
  for child in list(body):
   if child is not dlg:body.remove(child)
  extra+='dialog[open]{display:block;position:relative;inset:auto;transform:none;margin:24px auto;max-height:none;overflow:visible} dialog:not([open]){display:none}'
 else:extra+='dialog:not([open]){display:none}'
 if width<=900:extra+='.sidebar:not(.open){display:none}.mobile-cart-bar{position:relative;bottom:auto;left:auto;right:auto}.topbar{position:relative}'
 extra+=' .sidebar{height:auto;max-height:none}.sidebar nav{overflow:visible}.modal-head,.modal-actions{position:relative}.table-wrap{overflow:hidden}'
 data=lh.tostring(doc,encoding='unicode')
 pdf=output/(name+'.pdf');HTML(string=data,media_type='screen',base_url=str(source)).write_pdf(pdf,stylesheets=[CSS(string=extra)])
 document=fitz.open(pdf);pix=document[0].get_pixmap(matrix=fitz.Matrix(1.1,1.1));pix.save(output/(name+'.png'))
 results.append({'name':name,'width':width,'pages':len(document),'open_dialog_isolated':isdialog,'scope':'Static source DOM/CSS inspection; no native-browser or physical-device claim'})
 print(name,len(document),flush=True)
(output/'static-layout-results.json').write_text(json.dumps({'scope':'WeasyPrint paged-media inspection; responsive width rules selected explicitly, closed mobile sidebar hidden, and open dialog isolated. Scrolling, native dialog layer and device rendering are not verified.','views':results},indent=2))
