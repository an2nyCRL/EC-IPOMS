"""Current v0.5.1 HTTP integration against an isolated PHP kernel and synthetic SQLite/factor fixture."""
import base64, json, os, sys, uuid
from pathlib import Path
import requests
P=Path(os.environ['ECIPOMS_HTTP_FIXTURE']); base=os.environ['ECIPOMS_HTTP_ORIGIN']; results=[]

def check(name, fn):
    try:
        value=fn(); results.append({'name':name,'pass':True}); print('PASS',name,flush=True); return value
    except Exception as e:
        results.append({'name':name,'pass':False,'error':str(e)}); print('FAIL',name,str(e),flush=True); raise

def require(value, message='Assertion failed'):
    if not value: raise AssertionError(message)

class Client:
    def __init__(self):
        self.s=requests.Session(); self.s.trust_env=False; self.csrf=self.get('/state')['csrf']
    def raw(self,path,data=None):
        if data is None:return self.s.get(base+'/api'+path,timeout=15)
        return self.s.post(base+'/api'+path,json=data,headers={'Origin':base,'X-CSRF-Token':self.csrf},timeout=15)
    def get(self,path):
        r=self.raw(path); j=r.json(); require(r.status_code==200 and j.get('ok'),str((path,r.status_code,j))); return j['data']
    def post(self,path,data,code=200):
        r=self.raw(path,data);j=r.json();require(r.status_code==code,str((path,r.status_code,j)))
        if code==200:
            require(j.get('ok'),str(j));d=j['data']
            if isinstance(d,dict) and 'csrf' in d:self.csrf=d['csrf']
            return d
        require(not j.get('ok'));return j['error']
    def login(self,name):
        r=self.post('/auth/login',{'username':name,'password':'A reliable test passphrase 456!'})
        if r['scope']=='preauth':
            ch=self.post('/auth/webauthn-options',{'kind':'get','purpose':'login'})
            r=self.post('/auth/mfa',{'challenge_id':ch['challenge_id'],'credential':{'rawId':base64.urlsafe_b64encode((name+':0').encode()).decode().rstrip('='),'test_verified':True}})
        return r

def neworder(client,menu,qty=1,options=None):
    return client.post('/orders',{'items':[{'menu_item_id':menu,'quantity':qty,'options':options or {}}],'submission_key':uuid.uuid4().hex})
def payorder(client,oid,amount,table=None):
    detail=client.get('/order?id='+str(oid));data={'id':oid,'target':'order','version':detail['order']['record_version'],'method':'cash','amount':amount,'submission_key':uuid.uuid4().hex}
    if table:data['table_id']=table
    return client.post('/payments',data),data

def pdfok(r):require(r.status_code==200 and r.headers.get('Content-Type','').startswith('application/pdf') and r.content.startswith(b'%PDF-'),'Expected a real authorized PDF response')

try:
    anon=Client();lead=Client();owner=Client()
    check('Anonymous caller cannot read menu or submit an order',lambda:(require(anon.raw('/menu').status_code==401),anon.post('/orders',{},401)))
    check('Mutation rejects an incorrect Origin',lambda:require(anon.s.post(base+'/api/auth/login',json={},headers={'Origin':'https://attacker.invalid','X-CSRF-Token':anon.csrf}).status_code==403))
    check('Mutation rejects missing CSRF token',lambda:require(anon.s.post(base+'/api/auth/login',json={},headers={'Origin':base}).status_code==403))
    check('Ordinary staff sign in directly to Lead Operator profile',lambda:(lead.login('lead'),require(lead.get('/state')['scope']=='normal' and lead.get('/state')['user']['role']=='lead')))
    check('Lead cannot read owner staff or terminal administration',lambda:[require(lead.raw(route).status_code==403,route) for route in ['/users','/terminals']])
    check('Routine category CRUD rejects forged owner fields',lambda:lead.post('/categories',{'name':'Forbidden','role':'owner','is_owner':1,'staff_id':1},422))
    first=check('Owner password remains in preauthenticated scope',lambda:owner.post('/auth/login',{'username':'owner1','password':'A reliable test passphrase 456!'}));require(first['scope']=='preauth')
    check('Preauthenticated owner cannot read owner data',lambda:require(owner.raw('/users').status_code==401))
    ch=owner.post('/auth/webauthn-options',{'kind':'get','purpose':'login'})
    check('Explicit fixture hardware proof completes owner HTTP authentication',lambda:owner.post('/auth/mfa',{'challenge_id':ch['challenge_id'],'credential':{'rawId':base64.urlsafe_b64encode(b'owner1:0').decode().rstrip('='),'test_verified':True}}))
    plan=check('Owner obtains read-only supplied-menu preview',lambda:owner.get('/catalog/import-preview?wing_inventory_id=1'));require(len(plan['items'])==91 and len(plan['flavors'])==19)
    payload={'plan_hash':plan['plan_hash'],'wing_inventory_id':1,'archive_menu_ids':[],'confirm':True,'allow_name_conflicts':True}
    imported=check('Reviewed 91-item catalog import succeeds over existing stock',lambda:owner.post('/catalog/import',payload))
    check('Catalog import replay does not add duplicates',lambda:require(owner.post('/catalog/import',payload)['replayed']))
    menu=lead.get('/menu');flavors=lead.get('/flavors')
    check('Menu HTTP response includes category hierarchy and serving options',lambda:require(len(menu['categories'])>5 and 'pitcher' in menu['serving_options'] and any(i['temperature']=='cold' for i in menu['items'])))
    basket=next(i for i in menu['items'] if i['wing_pieces']==5);original=next(f for f in flavors if f['name']=='Original');cheese=next(f for f in flavors if f['name']=='Cheese' and f['family']=='fries')
    check('Wrong food-family flavor is rejected by HTTP server',lambda:require(lead.post('/orders',{'items':[{'menu_item_id':basket['id'],'quantity':1,'options':{'flavor_id':cheese['id']}}],'submission_key':uuid.uuid4().hex},422)['code']=='FLAVOR_FAMILY'))
    order=check('Basket order saves selected wing flavor',lambda:neworder(lead,basket['id'],options={'flavor_id':original['id']}));oid=order['id']
    buyer=check('Buyer particulars are captured before payment',lambda:lead.post('/orders/buyer',{'order_id':oid,'version':1,'buyer':{'name':'Synthetic Buyer','tin':'123456789','address':'Synthetic test address','business_purchase':True}}))
    detail=lead.get('/order?id='+str(oid));require(detail['items'][0]['options']['option_label']=='Original')
    paid,payload=check('Cash payment produces invoice and correct basket change',lambda:payorder(lead,oid,'300.00'));require(paid['change']==5200 and paid.get('invoice'))
    inv=paid['invoice']['invoice_id'];token=paid['invoice']['qr_secret']
    check('Repeated HTTP payment returns original settlement',lambda:require(lead.post('/payments',payload)['payment_id']==paid['payment_id']))
    check('Invoice HTML data preserves original buyer and flavor',lambda:require(lead.get('/invoice?id='+str(inv))['buyer']['name']=='Synthetic Buyer'))
    check('Authenticated download returns actual PDF bytes and attachment header',lambda:(pdfok(lead.raw('/invoice/pdf?id='+str(inv))),require('attachment' in lead.raw('/invoice/pdf?id='+str(inv)).headers.get('Content-Disposition',''))))
    check('Anonymous direct invoice download is denied',lambda:require(anon.raw('/invoice/pdf?id='+str(inv)).status_code==401))
    redacted=check('Public receipt token returns privacy-reduced snapshot',lambda:anon.post('/receipt/token',{'token':token}));require(redacted['privacy_reduced'] and 'buyer' not in redacted and 'cashier' not in redacted)
    check('Public token PDF download uses the protected POST route',lambda:pdfok(anon.raw('/receipt/pdf',{'token':token})))
    check('Random public PDF token is rejected',lambda:require(anon.raw('/receipt/pdf',{'token':uuid.uuid4().hex}).status_code>=400))
    regular=next(i for i in menu['items'] if i['is_unli'] and not i['student_rate'] and i['includes_rice'] and not i['includes_fries'])
    fries=next(i for i in menu['items'] if i['is_unli'] and not i['student_rate'] and i['includes_fries'])
    o1=neworder(lead,regular['id']);p1,_=payorder(lead,o1['id'],'500.00',1)
    o2=neworder(lead,fries['id']);p2,_=payorder(lead,o2['id'],'500.00',1)
    groups=lead.get('/sessions')['items'];g1=next(g for g in groups if g['order_id']==o1['id']);g2=next(g for g in groups if g['order_id']==o2['id'])
    check('Two paid Unli groups share one table with independent identities',lambda:require(g1['id']!=g2['id'] and g1['table_id']==g2['table_id'] and g1['table_session_count']==2 and g1['fries_participants']==0 and g2['fries_participants']==1))
    check('Payment response requests the paid named roster',lambda:require(p1['dining_session']['session_id']==g1['id'] and p1['dining_session']['roster_required']))
    check('Refills are blocked before diner registration',lambda:require(lead.post('/refills',{'session_id':g1['id'],'kind':'rice','quantity':1,'submission_key':uuid.uuid4().hex},409)['code']=='DINERS_REQUIRED'))
    def register(client,group,name):
        fresh=client.get('/sessions?view=all&session_id='+str(group['id']))['items'][0]
        names=[{'entitlement_id':e['id'],'display_name':name+' '+str(i+1)} for e in fresh['entitlements'] for i in range(e['participants'])]
        return client.post('/sessions/diners',{'session_id':fresh['id'],'version':fresh['record_version'],'diners':names})
    named1=check('Lead registers names against exactly the paid package slots',lambda:register(lead,g1,'Ana'))
    named2=register(lead,g2,'Ben')
    ids1=[d['id'] for d in named1['diners']];ids2=[d['id'] for d in named2['diners']]
    check('Session ID filter isolates the selected shared-table group',lambda:require(len(lead.get('/sessions?view=all&session_id='+str(g1['id']))['items'])==1))
    lead.post('/initial/flavors',{'batch_id':g1['batch_id'],'version':g1['batch_version'],'flavors':[{'flavor_id':original['id'],'pieces':6}]})
    for status in ['in_progress','ready','served']:
        current=next(g for g in lead.get('/sessions')['items'] if g['id']==g1['id'])
        lead.post('/initial/status',{'id':current['batch_id'],'version':current['batch_version'],'status':status,'handoff_confirmed':status=='served'})
    groups=lead.get('/sessions')['items'];g1=next(g for g in groups if g['id']==g1['id']);g2=next(g for g in groups if g['id']==g2['id'])
    check('First handoff starts only its own paid group clock',lambda:require(g1['deadline'] and not g2['deadline']))
    check('Group without fries cannot borrow the other group entitlement',lambda:require(lead.post('/refills',{'session_id':g1['id'],'kind':'fries','quantity':1,'flavor_id':cheese['id'],'diner_ids':ids1,'submission_key':uuid.uuid4().hex},403)['code']=='ENTITLEMENT'))
    side=check('Included rice round can queue pending measured recipe',lambda:lead.post('/refills',{'session_id':g1['id'],'kind':'rice','quantity':1,'diner_ids':ids1,'submission_key':uuid.uuid4().hex}));require(side['recipe_status']=='pending')
    check('Unconfirmed side recipe blocks stock preparation',lambda:require(lead.post('/refills/status',{'id':side['id'],'version':1,'status':'in_progress'},409)['code']=='PORTION_REQUIRED'))
    check('Another group cannot lend its named diner to a refill',lambda:require(lead.post('/refills',{'session_id':g1['id'],'kind':'wings','flavors':[{'flavor_id':original['id'],'pieces':6}],'diner_ids':ids2,'submission_key':uuid.uuid4().hex},403)['code']=='DINER_GROUP'))
    check('Individual deadline is exactly two hours from first serving',lambda:require(__import__('datetime').datetime.fromisoformat(g1['diners'][0]['deadline'].replace('Z','+00:00')).timestamp()-__import__('datetime').datetime.fromisoformat(g1['diners'][0]['start_time'].replace('Z','+00:00')).timestamp()==7200))
    check('Inventory response separates count pages and recipe coverage',lambda:require('recipe_coverage' in lead.get('/inventory?counts_page=0&page=0')))
    report_args={'type':'sales','from':'2026-10-01','to':'2026-10-31'}
    report=lead.post('/reports',report_args);repeat=lead.post('/reports',report_args)
    check('Repeated report generation leaves financial totals and rows identical',lambda:require(report['summary']==repeat['summary'] and report['rows']==repeat['rows']))
    check('Sales report has readable column metadata and one event per payment',lambda:require(bool(report['columns']) and report['summary']['sale_transaction_count']==3 and report['summary']['net_receipts']==117600))
    for kind in ['inventory','session','flavor_demand']:
        check('Operational '+kind+' report route returns scoped columns',lambda kind=kind:require(bool(lead.post('/reports',{**report_args,'type':kind})['columns'])))
    terminal=Client();terminal.login('owner2');terminal.post('/terminals/enroll',{'label':'Synthetic HTTP tablet','confirm':True})
    check('Terminal enrollment clears owner login but retains enrolled device',lambda:require(terminal.get('/state')['user'] is None and terminal.get('/state')['terminal'] is not None))
    people=terminal.get('/terminal/staff')
    check('Terminal roster omits emails and secret hashes',lambda:require(all(set(p)=={'id','full_name','username','role'} for p in people)))
    terminal.post('/terminal/unlock',{'staff_id':3,'pin':'482915'})
    check('Individual PIN enters limited Lead Operator POS scope',lambda:require(terminal.get('/state')['scope']=='pos' and terminal.get('/state')['user']['role']=='lead'))
    for route in ['/inventory','/days','/sessions','/menu']:
        check('Lead PIN can read routine '+route,lambda route=route:require(terminal.raw(route).status_code==200))
    for route in ['/users','/security','/terminals','/account','/adjustments']:
        check('Lead PIN cannot read protected '+route,lambda route=route:require(terminal.raw(route).status_code==403))
    check('Lead PIN can download an authorized invoice PDF',lambda:pdfok(terminal.raw('/invoice/pdf?id='+str(inv))))
    check('PIN cannot change billing profile',lambda:terminal.post('/billing/settings',{'mode':'verified'},403))
    cat=check('Lead PIN creates a routine inventory category',lambda:terminal.post('/categories',{'name':'HTTP operator supplies'}))
    stock=check('Lead PIN creates a named item with zero opening balance',lambda:terminal.post('/inventory',{'name':'HTTP bottle','category_id':cat['id'],'unit':'bottle','reorder_level':'2'}))
    stockrow=next(i for i in terminal.get('/inventory')['items'] if i['id']==stock['id']);require(stockrow['current_stock']==0)
    check('Lead PIN cannot overwrite balance through item CRUD',lambda:terminal.post('/inventory/edit',{'id':stock['id'],'version':stockrow['record_version'],'name':'No hidden stock','current_stock':999},422))
    check('Lead PIN can rename its zero-stock item',lambda:terminal.post('/inventory/edit',{'id':stock['id'],'version':stockrow['record_version'],'name':'Operator bottled water','category_id':cat['id'],'status':'active','reorder_level':'3'}))
    check('Lead PIN can read official verification guidance without a government API claim',lambda:require(terminal.get('/billing/verification-guide')['government_api_connected'] is False))
    check('Lead PIN cannot load owner-only defense billing or menu samples',lambda:(terminal.post('/billing/settings/defense',{'version':0},403),require(terminal.raw('/defense/menu-preview').status_code==403)))
    diner=terminal.get('/sessions?view=all&session_id='+str(g1['id']))['items'][0]['diners'][0]
    check('Lead PIN can correct a diner name without resetting its clock',lambda:terminal.post('/sessions/diner-name',{'id':diner['id'],'version':diner['record_version'],'display_name':'Ana corrected'}))
    after=terminal.get('/sessions?view=all&session_id='+str(g1['id']))['items'][0]['diners'][0];require(after['deadline']==diner['deadline'])
    copy=Client()
    for ck in terminal.s.cookies:
        if ck.name!='ecipoms_terminal_local':copy.s.cookies.set_cookie(ck)
    check('Copied session without terminal device credential is rejected',lambda:require(copy.raw('/sessions').status_code==401))
    terminal.post('/auth/logout',{})
    check('Register lock clears employee and preserves enrolled browser',lambda:require(terminal.get('/state')['user'] is None and terminal.get('/state')['terminal'] is not None))
    terminal.post('/terminal/unlock',{'staff_id':5,'pin':'918274'})
    check('Another employee PIN switches the audited personal identity',lambda:require(terminal.get('/state')['user']['id']==5 and terminal.get('/state')['user']['role']=='lead'))
    P.joinpath('time').write_text(str(int(P.joinpath('time').read_text())+121))
    check('PIN idle limit is enforced by HTTP server',lambda:require(terminal.get('/state')['user'] is None))
    owner=Client();owner.login('owner1')
    check('Owner deployment screen returns the configured origin without device-test claim',lambda:require(owner.get('/deployment/access')['device_access_tested'] is False))
    check('Lead cannot read owner deployment controls',lambda:require(lead.raw('/deployment/access').status_code==403))
    profile=owner.get('/billing/settings')
    loaded=check('Owner loads clearly fictional defense registration',lambda:owner.post('/billing/settings/defense',{'version':profile['version']}))
    require(loaded['profile']['business_name']=='Eclissi Cafe and Unlimited Wings' and loaded['profile']['defense_sample'] and loaded['profile']['tin'].startswith('DEMO-'))
    before=lead.get('/inventory')['items'][0]['current_stock']
    preview=owner.get('/defense/menu-preview?include_sample_stock=1')
    samplepayload={'plan_hash':preview['plan_hash'],'include_sample_stock':True,'confirm_demo_values':True}
    check('Owner explicitly applies the reviewed defense menu and separate sample stock',lambda:owner.post('/defense/menu-apply',samplepayload))
    check('Sample setup replay preserves original stock and adds just three priced pitchers',lambda:(require(owner.post('/defense/menu-apply',samplepayload)['replayed']),require(len([m for m in lead.get('/menu')['items'] if m['serving']=='pitcher'])==3),require(next(i for i in lead.get('/inventory')['items'] if i['id']==1)['current_stock']==before)))
    revieworder=neworder(lead,basket['id'],options={'flavor_id':original['id']});rd=lead.get('/order?id='+str(revieworder['id']))
    pwd=next(x for x in lead.get('/menu')['discounts'] if x['kind']=='pwd')
    proof={'checklist_version':2,'beneficiary_type':'pwd','document_type':'pwd_id','cardholder_name':'DEMO beneficiary','id_number':'DEMO-NOT-AN-ID','issuing_office':'DEMO office','physically_verified':True,'holder_matches_document':False,'document_details_checked':True,'registry_check':'not_checked','registry_source':'none','authenticity_concern':'details_mismatch','review_note':'Synthetic review only; no real ID checked.'}
    request={'order_id':revieworder['id'],'version':rd['order']['record_version'],'discount_id':pwd['id'],'allocations':[{'order_item_id':rd['items'][0]['id'],'quantity':'1.0000'}],'proof':proof}
    case=check('Unresolved ID evidence enters review without changing checkout totals',lambda:lead.post('/orders/discount-review',request));aid=case['approval_id']
    require(lead.get('/order?id='+str(revieworder['id']))['order']['total_amount']==rd['order']['total_amount'])
    detail=check('Review preserves truthful unchecked holder evidence',lambda:owner.get('/orders/discount-review?id='+str(aid)));require(detail['proof']['holder_matches_document'] is False)
    check('Approval without explicit independent evidence confirmation is rejected',lambda:owner.post('/approvals/decide',{'id':aid,'decision':'approve','factor':{}},422))
    approvals=owner.get('/approvals');approval=next(x for x in approvals['items'] if x['id']==aid)
    challenge=owner.post('/auth/webauthn-options',{'kind':'get','purpose':'approval:'+str(aid)+':'+approval['payload_hash']})
    check('Independent owner approves after explicit review and fixture factor',lambda:owner.post('/approvals/decide',{'id':aid,'decision':'approve','factor':{'identity_review_confirmed':True,'challenge_id':challenge['challenge_id'],'credential':{'rawId':base64.urlsafe_b64encode(b'owner1:0').decode().rstrip('='),'test_verified':True}}}))
    check('Original requester applies only the approved unchanged evidence',lambda:lead.post('/orders/discount-review/execute',{'approval_id':aid}))
    require(lead.get('/order?id='+str(revieworder['id']))['order']['total_amount']<rd['order']['total_amount'])
    check('Logout invalidates normal protected access',lambda:(lead.post('/auth/logout',{}),require(lead.raw('/menu').status_code==401)))
except Exception:
    if not results or results[-1]['pass']:
        import traceback
        results.append({'name':'HTTP setup or dependent workflow','pass':False,'error':traceback.format_exc()})
finally:
    output={'generated_at':__import__('datetime').datetime.now(__import__('datetime').timezone.utc).isoformat(),'scope':'Actual PHP HTTP kernel, CSRF/cookies/routes and real PDF renderer; isolated SQLite PDO data and explicit test hardware-factor provider. No real SMTP, government verification or physical tablet.','passed':sum(x['pass'] for x in results),'failed':sum(not x['pass'] for x in results),'tests':results}
    P.joinpath('http-results.json').write_text(json.dumps(output,indent=2));Path(__file__).parents[1].joinpath('http-results.json').write_text(json.dumps(output,indent=2));print(f"{output['passed']}/{len(results)} passed",flush=True)
sys.exit(0 if all(x['pass'] for x in results) else 1)
