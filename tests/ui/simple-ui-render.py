from pathlib import Path
import sys, os
if os.environ.get("ECIPOMS_PYTHON_DEPS"):
 sys.path.insert(0,os.environ["ECIPOMS_PYTHON_DEPS"])
import json,re
from lxml import html as lh
import tinycss2,fitz
from weasyprint import HTML,CSS
Q=Path(os.environ.get('ECIPOMS_QA','/tmp/ecipoms-ui-v062'));OUT=Q/os.environ.get('ECIPOMS_UI_RENDER_DIR','static-visuals');OUT.mkdir(exist_ok=True)
def media(css,width,height):
 out=[]
 for rule in tinycss2.parse_stylesheet(css,skip_whitespace=False,skip_comments=True):
  if rule.type=='at-rule' and rule.lower_at_keyword=='media':
   query=tinycss2.serialize(rule.prelude).strip();ok=False
   for part in query.split(','):
    match='print' not in part
    for mode,axis,value in re.findall(r'(max|min)-(width|height)\s*:\s*(\d+)px',part):
     size=width if axis=='width' else height;match=match and (size<=int(value) if mode=='max' else size>=int(value))
    ok=ok or match
   if ok:out.append(media(tinycss2.serialize(rule.content),width,height))
  else:out.append(tinycss2.serialize([rule]))
 return ''.join(out)
selected=[('ui-snapshots',x.stem) for x in sorted((Q/'ui-snapshots').glob('*.html'))]
requested=set(filter(None,os.environ.get('ECIPOMS_UI_VIEWS','').split(',')))
if requested:selected=[(folder,name) for folder,name in selected if name in requested]
results=[]
for folder,name in selected:
 source=Q/folder/(name+'.html');width=int(name.rsplit('-',1)[1]);height=2000 if width>600 else 2600
 doc=lh.fromstring(source.read_text())
 for tag in doc.xpath('//style'):tag.text=media(tag.text or '',width,height)
 for detail in doc.xpath('//details[not(@open)]'):
  for child in list(detail):
   if child.tag!='summary':detail.remove(child)
 extra=f'@page{{size:{width}px {height}px;margin:0}} html,body{{width:{width}px;margin:0}} body{{font-family:DejaVu Sans,sans-serif}}'
 if doc.xpath('//dialog[@open]'):
  dlg=doc.xpath('//dialog[@open]')[0];body=doc.xpath('//body')[0]
  for child in list(body):
   if child is not dlg:body.remove(child)
  extra+='dialog[open]{display:block;position:relative;inset:auto;transform:none;margin:24px auto;max-height:none;overflow:visible}dialog:not([open]){display:none}'
 else:extra+='dialog:not([open]){display:none}'
 if width<=900:extra+='.sidebar:not(.open){display:none}.mobile-cart-bar{position:relative;bottom:auto;left:auto;right:auto}.topbar{position:relative}'
 extra+=' .sidebar{height:auto;max-height:none}.sidebar nav{overflow:visible}.modal-head,.modal-actions{position:relative}.table-wrap{overflow:hidden}'
 pdf=OUT/(name+'.pdf');HTML(string=lh.tostring(doc,encoding='unicode'),media_type='screen',base_url=str(source.parent)).write_pdf(pdf,stylesheets=[CSS(string=extra)])
 rendered=fitz.open(pdf)
 for n in range(min(2,len(rendered))):rendered[n].get_pixmap(matrix=fitz.Matrix(1,1)).save(OUT/(name+(''if n==0 else '-p2')+'.png'))
 results.append({'name':name,'width':width,'pages':len(rendered),'method':'WeasyPrint static source DOM/CSS; responsive media queries selected, collapsed details hidden, closed mobile sidebar hidden, open modal isolated'})
 print(name,len(rendered),flush=True)
(OUT/'simple-static-layout-results.json').write_text(json.dumps({'scope':'Static WeasyPrint rendering of actual jsdom snapshots. Native Chromium launch was blocked by runtime socket policy. Paged-media responsive query and closed sidebar/details substitutions are recorded. No native browser, focus, scroll, touch, physical-device or Dompdf claim.','views':results},indent=2)+'\n')
