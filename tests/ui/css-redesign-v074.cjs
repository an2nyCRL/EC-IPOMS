/* Source/CSS contract checks. No layout engine, screenshots or browser are used.
 * Requires jsdom >=31 (CSS.supports), Python tinycss2, and PHP for shell rendering.
 * ECIPOMS_DOM_MODULES, ECIPOMS_PHP, ECIPOMS_CSS_PYTHONPATH and an optional
 * ECIPOMS_CSS_BASELINE directory can select local development dependencies.
 * Conditional styles are selected for explicit fixture profiles before CSSOM
 * computes the cascade. Hover is represented by an equally specific attribute.
 */
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const {JSDOM,VirtualConsole}=require(process.env.ECIPOMS_DOM_MODULES?path.join(process.env.ECIPOMS_DOM_MODULES,'jsdom'):'jsdom');
const root=process.env.ECIPOMS_SOURCE||path.resolve(__dirname,'../..');
const files=['app.css','auth-v064.css','inventory-v064.css','reports-v064.css','payment-qr-v064.css','service-v064.css'];
const baseline=process.env.ECIPOMS_CSS_BASELINE||'';
const source=files.map(name=>({name,path:path.join(root,'public/assets',name),text:fs.readFileSync(path.join(root,'public/assets',name),'utf8')}));
const sha=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
const checks=[],notes=[],unsupported=[];
function test(name,fn){try{fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.error('FAIL '+name+': '+error.message);}}

// Tinycss2 preserves invalid declaration text, unlike CSSOM, which can discard it.
const python=String.raw`import json,pathlib,sys,tinycss2
result={'rules':[],'declarations':[],'errors':[]}
def selector_parts(tokens):
 parts=[];part=[]
 for token in tokens:
  if token.type=='literal' and token.value==',':parts.append(tinycss2.serialize(part).strip());part=[]
  else:part.append(token)
 parts.append(tinycss2.serialize(part).strip());return parts
def walk(rules,file,context):
 for rule in rules:
  if rule.type=='error':result['errors'].append({'file':file,'line':rule.source_line,'message':rule.message})
  elif rule.type=='at-rule' and rule.content is not None:
   walk(tinycss2.parse_rule_list(rule.content,skip_comments=True,skip_whitespace=True),file,context+['@'+rule.lower_at_keyword+' '+tinycss2.serialize(rule.prelude).strip()])
  elif rule.type=='qualified-rule':
   row={'file':file,'line':rule.source_line,'selector':tinycss2.serialize(rule.prelude).strip(),'selectors':selector_parts(rule.prelude),'context':context,'declarations':[]}
   for declaration in tinycss2.parse_declaration_list(rule.content,skip_comments=True,skip_whitespace=True):
    if declaration.type=='error':result['errors'].append({'file':file,'line':declaration.source_line,'message':declaration.message})
    elif declaration.type=='declaration':
     entry={'file':file,'line':declaration.source_line,'property':declaration.lower_name,'value':tinycss2.serialize(declaration.value).strip(),'important':declaration.important,'selector':row['selector'],'context':context}
     row['declarations'].append(entry);result['declarations'].append(entry)
   result['rules'].append(row)
for name in sys.argv[1:]:walk(tinycss2.parse_stylesheet(pathlib.Path(name).read_text(),skip_comments=True,skip_whitespace=True),pathlib.Path(name).name,[])
print(json.dumps(result))`;
function parse(paths){const env={...process.env};if(env.ECIPOMS_CSS_PYTHONPATH)env.PYTHONPATH=env.ECIPOMS_CSS_PYTHONPATH+(env.PYTHONPATH?path.delimiter+env.PYTHONPATH:'');return JSON.parse(execFileSync(env.ECIPOMS_PYTHON||'python3',['-c',python,...paths],{env,encoding:'utf8',maxBuffer:12*1024*1024}));}
const parsed=parse(source.map(s=>s.path));
const vars=new Map(parsed.declarations.filter(d=>d.property.startsWith('--')).map(d=>[d.property,d.value]));
function resolve(value,seen=new Set()){
  return value.replace(/var\(\s*(--[\w-]+)\s*(?:,([^()]*))?\)/g,(whole,name,fallback)=>{
    assert(!seen.has(name),'Circular custom property '+name);
    assert(vars.has(name)||fallback!==undefined,'Undefined custom property '+name);
    return resolve(vars.get(name)??fallback,new Set([...seen,name]));
  });
}
const probe=new JSDOM('').window;
test('All six stylesheets and their raw declarations parse without recovery errors',()=>assert.deepEqual(parsed.errors,[]));
test('The value validator rejects invalid dimensions and unknown display keywords',()=>{
  assert.equal(probe.CSS.supports('width','12frr'),false);assert.equal(probe.CSS.supports('display','not-a-display'),false);
  assert.equal(probe.CSS.supports('grid-template-columns','repeat(auto-fit, minmax(220px, 1fr))'),true);
});
test('Every declaration has a valid value after resolving custom properties',()=>{
  const errors=[];
  for(const d of parsed.declarations){if(d.property.startsWith('--'))continue;let value;try{value=resolve(d.value);}catch(error){errors.push({...d,message:error.message});continue;}
    if(probe.CSS.supports(d.property,value))continue;
    const paired=d.property==='-webkit-print-color-adjust'&&value==='exact'&&parsed.declarations.some(s=>s.file===d.file&&s.selector===d.selector&&s.property==='print-color-adjust'&&s.value==='exact'&&JSON.stringify(s.context)===JSON.stringify(d.context));
    if(paired){unsupported.push({file:d.file,line:d.line,property:d.property,note:'WebKit compatibility prefix; paired standard declaration validated.'});continue;}
    errors.push({...d,resolved:value});
  }
  assert.deepEqual(errors,[]);
});
test('All referenced palette, spacing and typography variables are defined',()=>{
  const missing=[];for(const s of source)for(const match of s.text.matchAll(/var\(\s*(--[\w-]+)/g))if(!vars.has(match[1]))missing.push({file:s.name,variable:match[1]});assert.deepEqual(missing,[]);
});
test('All selectors are supported or isolated vendor compatibility selectors',()=>{
  const errors=[];for(const rule of parsed.rules)for(const selector of rule.selectors){if(probe.CSS.supports('selector('+selector+')'))continue;if(selector.includes('::-webkit-details-marker')){unsupported.push({file:rule.file,line:rule.line,selector,note:'Isolated WebKit details marker compatibility rule.'});continue;}errors.push({file:rule.file,line:rule.line,selector});}assert.deepEqual(errors,[]);
});
test('Components use flat fills and compact radii, with shadows limited to overlays',()=>{
  const errors=[];for(const d of parsed.declarations){const value=resolve(d.value);if(/(?:linear|radial|conic)-gradient\(/.test(value))errors.push({...d,reason:'Decorative gradient'});
    if(d.property==='border-radius'||/^border-.*-radius$/.test(d.property))for(const m of value.matchAll(/([0-9.]+)px\b/g))if(Number(m[1])>6)errors.push({...d,reason:'Radius exceeds component scale'});
    if(d.property==='box-shadow'&&value!=='none'&&!/dialog|#toast|\.aa-reauth|\.payment-qr-expanded/.test(d.selector))errors.push({...d,reason:'Decorative surface shadow'});
  }assert.deepEqual(errors,[]);
});
const classes=rules=>new Set(rules.flatMap(r=>[...r.selector.matchAll(/\.([_a-zA-Z][\w-]*)/g)].map(m=>m[1])));
let baselineReview=null;
if(baseline){
  const previous=parse(files.map(file=>path.join(baseline,file))),old=classes(previous.rules),current=classes(parsed.rules);
  baselineReview={previous_classes:old.size,current_classes:current.size,missing_classes:[...old].filter(name=>!current.has(name))};
  test('The redesign retains the baseline component and state class coverage',()=>assert.deepEqual(baselineReview.missing_classes,[]));
}else notes.push('Baseline class comparison was not run; set ECIPOMS_CSS_BASELINE to the previous public/assets directory.');

test('The PHP shell loads exactly these six stylesheets in order with matching SHA-256 URLs',()=>{
  const html=execFileSync(process.env.ECIPOMS_PHP||'php',['-n',path.join(root,'views/shell.php')],{encoding:'utf8'});
  const dom=new JSDOM(html,{url:'https://fixture.test'});try{const links=[...dom.window.document.querySelectorAll('link[rel=stylesheet]')].map(link=>new URL(link.href));assert.deepEqual(links.map(url=>path.basename(url.pathname)),files);for(let i=0;i<files.length;i++)assert.equal(links[i].searchParams.get('v'),sha(source[i].text),files[i]);}finally{dom.window.close();}
});

function media(condition,profile){
  assert(condition.startsWith('@media '),'Unsupported conditional CSS: '+condition);
  return condition.slice(7).split(',').some(query=>query.trim().split(/\s+and\s+/).every(part=>{
    part=part.trim();if(part==='print')return profile.medium==='print';if(part==='screen')return profile.medium==='screen';
    let m=part.match(/^\(max-(width|height):\s*([\d.]+)px\)$/);if(m)return profile[m[1]]<=Number(m[2]);
    m=part.match(/^\(pointer:\s*(coarse|fine)\)$/);if(m)return profile.pointer===m[1];
    if(part==='(prefers-reduced-motion: reduce)')return Boolean(profile.reducedMotion);
    if(part==='(forced-colors: active)')return Boolean(profile.forcedColors);
    throw new Error('The source contract fixture does not support this media condition: '+part);
  }));
}
const fixture=String.raw`<div class="shell"><aside class="sidebar" id="audit-sidebar"><nav class="nav"><button class="active" aria-current="page" id="audit-nav">Inventory</button></nav></aside><main class="workspace"><div id="content" class="content">
<section id="audit-other"><nav class="tabs"><button class="active" aria-selected="true" id="audit-tab">Current</button></nav><button class="nav-backdrop" hidden id="audit-backdrop"></button>
<div class="pos-grid"><section>Menu</section><aside class="cart" id="audit-cart">Cart</aside></div><button class="mobile-cart-bar" id="audit-cart-bar">View cart</button>
<div class="field"><label for="audit-input">Quantity</label><input id="audit-input"><small class="hint">Count real stock.</small></div><div class="password-control"><input type="password" id="audit-shared-password"><button id="audit-shared-reveal" aria-pressed="false">Show</button></div>
<section class="aa-auth"><div class="auth-main"><div class="auth-box"><form class="aa-form"><div class="aa-field"><label for="audit-account-input">Username</label><input id="audit-account-input"><small class="aa-error">Enter your username.</small></div><div class="aa-password"><input type="password"><button class="aa-reveal" aria-pressed="true" id="audit-reveal">Hide</button></div></form></div></div></section>
<nav class="aa-staff-tabs"><button aria-pressed="true" id="audit-staff-tab">Employees</button></nav><section data-aa-access-panel hidden id="audit-access-hidden">Private editor</section>
<section class="inv-workspace"><div class="inv-metrics"><div><span>Items</span><strong>12</strong></div></div><div class="inv-toolbar" id="audit-inv-toolbar"><label class="inv-search" id="audit-inv-search">Search items<input type="search" placeholder="Ingredients or packaging"></label><label class="inv-check" id="audit-inv-archived"><input type="checkbox"> Include archived</label><button>Refresh</button></div><div class="table-wrap inv-table-wrap" tabindex="0"><table class="inv-table"><thead><tr><th>Item</th></tr></thead><tbody><tr><td><span class="inv-mobile-label">Item</span><div class="inv-cell"><button class="small" id="audit-inv-row">Count</button></div></td></tr></tbody></table></div></section>
<section class="reports-filter"><form><div class="reports-filter-grid"><input id="audit-report-date" type="date"></div><p id="reports-staff-help" hidden>Staff scope</p><p id="reports-stale" hidden>Filters changed</p></form></section>
<div class="table-filters"><button aria-pressed="true" id="audit-table-filter">Occupied</button></div><section class="flavor-picker"><article class="flavor-choice selected"><button class="flavor-choice-button" aria-pressed="true" id="audit-flavor"><span class="flavor-choice-check">✓</span>Garlic</button></article><div class="flavor-diner-count" hidden id="audit-flavor-hidden"><input type="number"></div></section>
<section class="payment-settings-grid"><div class="card payment-qr-preview"><div id="qr-preview-image"><img class="payment-qr-image" id="audit-qr-preview" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="></div><div class="payment-qr-remove hidden" id="audit-qr-remove">Remove?</div></div></section><div class="gcash-checkout" id="audit-gcash"><img id="audit-qr-checkout" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="></div>
</section><div id="report-result"><article id="report-output" class="card reports-output"><div class="card-header"><h2 id="report-title" tabindex="-1">Sales</h2><div class="actions no-print"><button>Print</button></div></div><section class="reports-section"><div class="table-wrap reports-table-wrap" tabindex="0"><table><thead><tr><th>Amount</th></tr></thead><tbody><tr><td class="reports-numeric">123.45</td></tr></tbody></table></div></section></article></div></div></main></div>
<dialog open id="modal"><form class="inv-form"><fieldset class="inv-receive-batch" hidden id="audit-batch"><input></fieldset><p class="form-error" id="audit-error"></p><p class="form-error" id="audit-message">A saved result needs review.</p></form></dialog>
<dialog open class="payment-qr-expanded"><header class="payment-qr-expanded-head"><h2>GCash</h2><button id="audit-qr-close">Close</button></header><img id="audit-qr-expanded" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="></dialog>`;
function styled(profile){const errors=[],vc=new VirtualConsole();vc.on('jsdomError',error=>errors.push(error.message));const dom=new JSDOM('<!doctype html><html><head></head><body>'+fixture+'</body></html>',{pretendToBeVisual:true,url:'https://fixture.test',virtualConsole:vc});
  for(const file of files){const style=dom.window.document.createElement('style');style.textContent=parsed.rules.filter(r=>r.file===file&&r.context.every(c=>media(c,profile))).map(r=>r.selector.replace(/:hover\b/g,'[data-audit-hover]')+'{'+r.declarations.map(d=>d.property+':'+d.value+(d.important?' !important':'')+';').join('')+'}').join('\n');dom.window.document.head.append(style);}
  if(profile.medium==='print')dom.window.document.body.className='print-report';
  const q=selector=>{const node=dom.window.document.querySelector(selector);assert(node,'Missing contract fixture '+selector);return node;},css=selector=>dom.window.getComputedStyle(typeof selector==='string'?q(selector):selector);return {dom,errors,q,css};
}
const desktop={width:1440,height:900,pointer:'fine',medium:'screen'};
test('Combined hidden/error rules keep private editors and unused batch/QR/flavor fields hidden',()=>{
  for(const profile of [desktop,{...desktop,width:375,pointer:'coarse'}]){const a=styled(profile);try{assert.deepEqual(a.errors,[]);for(const id of ['audit-backdrop','audit-access-hidden','audit-flavor-hidden','audit-qr-remove','reports-staff-help','reports-stale','audit-batch','audit-error'])assert.equal(a.css('#'+id).display,'none',id);assert.notEqual(a.css('#audit-message').display,'none');a.q('#audit-batch').hidden=false;assert.notEqual(a.css('#audit-batch').display,'none');}finally{a.dom.window.close();}}
});
test('Invalid controls retain a visible border and keyboard focus remains identifiable',()=>{
  const a=styled(desktop);try{for(const id of ['audit-input','audit-account-input','audit-report-date']){const input=a.q('#'+id),before=a.css(input).borderTopColor;input.setAttribute('aria-invalid','true');const after=a.css(input).borderTopColor;assert.notEqual(after,before,id);input.focus();assert.equal(a.dom.window.document.activeElement,input);assert(parseFloat(a.css(input).outlineWidth)>=2,id+' focus outline');assert.notEqual(a.css(input).outlineStyle,'none');}a.q('#report-title').focus();assert(parseFloat(a.css('#report-title').outlineWidth)>=2);}finally{a.dom.window.close();}
});
test('Selected navigation, filters, flavor and reveal controls keep their cues on hover',()=>{
  const a=styled(desktop);try{
    // A transparent flavor button already displays its selected parent's fill.
    // Compare the visible solid background instead of treating that transparency as a loss of state.
    const background=node=>{for(let current=node;current;current=current.parentElement){const color=a.css(current).backgroundColor;if(color!=='transparent'&&color!=='rgba(0, 0, 0, 0)')return color;}return 'transparent';};
    for(const id of ['audit-nav','audit-tab','audit-staff-tab','audit-table-filter','audit-flavor','audit-reveal']){const node=a.q('#'+id),css=a.css(node),before={color:css.color,background:background(node),left:css.borderLeftColor,bottom:css.borderBottomColor};node.setAttribute('data-audit-hover','');const after=a.css(node);assert.equal(after.color,before.color,id+' text');assert.equal(background(node),before.background,id+' selected fill');if(id==='audit-nav')assert.equal(after.borderLeftColor,before.left,id+' edge');if(id.includes('tab'))assert.equal(after.borderBottomColor,before.bottom,id+' underline');}
  }finally{a.dom.window.close();}
});
test('Desktop and mobile navigation/cart states retain their intended visibility and positioning',()=>{
  for(const profile of [desktop,{...desktop,width:375,pointer:'coarse'}]){const a=styled(profile);try{const mobile=profile.width<=600;assert.equal(a.css('#audit-sidebar').display,mobile?'none':'flex');assert.equal(a.css('#audit-cart').display,mobile?'none':'block');a.q('#audit-sidebar').classList.add('open');a.q('#audit-cart').classList.add('open');assert.equal(a.css('#audit-sidebar').display,'flex');if(mobile){assert.equal(a.css('#audit-sidebar').position,'fixed');assert.equal(a.css('#audit-cart').position,'fixed');assert.equal(a.css('#audit-cart-bar').display,'flex');assert(parseFloat(a.css('#audit-sidebar').zIndex)>parseFloat(a.css('#audit-cart').zIndex));}}finally{a.dom.window.close();}}
});
test('Phone/tablet/coarse controls retain readable text, touch targets and full-row mobile inventory search',()=>{
  for(const profile of [{...desktop,width:375,pointer:'coarse'},{...desktop,width:390,pointer:'coarse'},{...desktop,width:768,pointer:'coarse'},{...desktop,width:1100,pointer:'coarse'}]){const a=styled(profile);try{for(const id of ['audit-account-input','audit-report-date'])assert(parseFloat(a.css('#'+id).fontSize)>=16,id+' font at '+profile.width);for(const id of ['audit-shared-reveal','audit-reveal','audit-inv-row','audit-qr-close'])assert(parseFloat(a.css('#'+id).minHeight)>=44,id+' target at '+profile.width);if(profile.width<=600){assert.equal(a.css('#audit-inv-toolbar').flexWrap,'wrap');assert.equal(a.css('#audit-inv-search').flexBasis,'100%','Mobile search must occupy its own flex row');assert.equal(a.css('#audit-inv-search').width,'100%');assert.equal(a.css('#audit-inv-search').minWidth,'0px');assert.equal(a.css('#audit-inv-archived').width,'auto');assert.notEqual(a.css('#audit-inv-archived').flexBasis,'100%','Archived checkbox leaves room for Refresh');}else assert.notEqual(a.css('#audit-inv-search').flexBasis,'100%','Wider layouts retain their inline search');}finally{a.dom.window.close();}}
});
test('Financial tables retain numeric alignment, scroll boundaries and sticky headings',()=>{
  const a=styled(desktop);try{assert.equal(a.css('.reports-numeric').textAlign,'right');assert.equal(a.css('.reports-numeric').whiteSpace,'nowrap');assert.equal(a.css('.reports-table-wrap').overflow,'auto');assert(parseFloat(a.css('.reports-table-wrap').maxHeight)>0);assert.equal(a.css('.reports-table-wrap th').position,'sticky');assert.equal(a.q('.reports-table-wrap').tabIndex,0);}finally{a.dom.window.close();}
});
test('QR images preserve their proportions, white background and uncropped source',()=>{
  for(const profile of [desktop,{...desktop,width:375,pointer:'coarse'}]){const a=styled(profile);try{for(const id of ['audit-qr-preview','audit-qr-checkout','audit-qr-expanded']){const css=a.css('#'+id);assert.equal(css.height,'auto',id);assert.equal(css.maxHeight,'none',id);assert.equal(css.objectFit,'contain',id);assert.equal(css.filter,'none',id);assert.equal(css.transform,'none',id);assert.equal(css.backgroundColor,'rgb(255, 255, 255)',id);assert.notEqual(css.maxWidth,'none',id+' needs a width bound');assert.equal(css.clipPath,'none',id);}}finally{a.dom.window.close();}}
});
test('Print isolates the report and removes table scrolling without suppressing data rows',()=>{
  const a=styled({...desktop,width:794,medium:'print'});try{assert.equal(a.css('#audit-other').display,'none');assert.equal(a.css('#report-result').display,'block');assert.equal(a.css('#report-output .actions').display,'none');assert.equal(a.css('.reports-table-wrap').maxHeight,'none');assert.equal(a.css('.reports-table-wrap').overflow,'visible');assert.equal(a.css('.reports-table-wrap th').position,'static');assert.equal(a.css('.reports-table-wrap thead').display,'table-header-group');assert.equal(a.css('.reports-table-wrap tr').breakInside,'avoid');assert.notEqual(a.css('.reports-numeric').display,'none');}finally{a.dom.window.close();}
});
probe.close();
const report={suite:'Combined stylesheet source and CSSOM contracts v0.7.4',generated_at:new Date().toISOString(),passed:checks.filter(c=>c.pass).length,failed:checks.filter(c=>!c.pass).length,stylesheet_hashes:Object.fromEntries(source.map(s=>[s.name,sha(s.text)])),source_declarations:parsed.declarations.length,source_rules:parsed.rules.length,baseline_review:baselineReview,compatibility_exceptions:unsupported,notes,scope:'Tinycss2 parses original declarations; jsdom CSS.supports validates values and selectors. Static component/state fixtures compute all six stylesheets in source order after explicit media selection; hover is emulated by an equally specific attribute. Native PHP verifies actual asset links. No rendered browser, geometric layout, device, camera scan or physical print verification.',checks};
fs.writeFileSync(path.join(root,'tests/ui/css-redesign-v074-results.json'),JSON.stringify(report,null,2)+'\n');
console.log(JSON.stringify({passed:report.passed,failed:report.failed,declarations:report.source_declarations,rules:report.source_rules}));process.exitCode=report.failed?1:0;
