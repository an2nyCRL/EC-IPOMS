/* Render the actual PHP shell and verify cache URLs against asset bytes in isolated fixtures. */
const fs=require('fs'),path=require('path'),os=require('os'),assert=require('assert/strict'),crypto=require('crypto');
const {execFileSync}=require('child_process');
const root=process.env.ECIPOMS_SOURCE||path.resolve(__dirname,'../..');
const php=process.env.ECIPOMS_PHP||'php',checks=[];
const sha=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
const render=source=>execFileSync(php,['-n',path.join(source,'views/shell.php')],{encoding:'utf8'});
function versions(html){
  assert.match(html,/<script type="module"/);
  const js=html.match(/src="\/assets\/app\.js\?v=([^"]+)"/);
  const css=html.match(/href="\/assets\/app\.css\?v=([^"]+)"/);
  assert(js&&css,'Both application assets need versioned URLs');
  return {js:js[1],css:css[1]};
}
function test(name,fn){try{fn();checks.push({name,pass:true});console.log('PASS '+name);}catch(error){checks.push({name,pass:false,error:error.message});console.log('FAIL '+name+': '+error.message);}}
const temporary=fs.mkdtempSync(path.join(os.tmpdir(),'ecipoms-assets-'));
try{
  fs.mkdirSync(path.join(temporary,'views'));
  fs.mkdirSync(path.join(temporary,'public/assets'),{recursive:true});
  fs.copyFileSync(path.join(root,'views/shell.php'),path.join(temporary,'views/shell.php'));
  for(const file of ['app.js','app.css'])fs.copyFileSync(path.join(root,'public/assets',file),path.join(temporary,'public/assets',file));
  test('Actual PHP shell versions both module and stylesheet URLs by their current bytes',()=>{
    const current=versions(render(root));
    assert.equal(current.js,sha(fs.readFileSync(path.join(root,'public/assets/app.js'))));
    assert.equal(current.css,sha(fs.readFileSync(path.join(root,'public/assets/app.css'))));
  });
  test('A JavaScript change produces a new JavaScript URL without changing the stylesheet URL',()=>{
    const before=versions(render(temporary));
    fs.appendFileSync(path.join(temporary,'public/assets/app.js'),'\n/* isolated cache-version fixture */\n');
    const after=versions(render(temporary));
    assert.notEqual(after.js,before.js);assert.equal(after.css,before.css);
    assert.equal(after.js,sha(fs.readFileSync(path.join(temporary,'public/assets/app.js'))));
  });
  test('A stylesheet change produces a new stylesheet URL without changing the JavaScript URL',()=>{
    const before=versions(render(temporary));
    fs.appendFileSync(path.join(temporary,'public/assets/app.css'),'\n/* isolated cache-version fixture */\n');
    const after=versions(render(temporary));
    assert.notEqual(after.css,before.css);assert.equal(after.js,before.js);
    assert.equal(after.css,sha(fs.readFileSync(path.join(temporary,'public/assets/app.css'))));
  });
}finally{fs.rmSync(temporary,{recursive:true,force:true});}
const result={suite:'PHP shell content-based asset versions',passed:checks.filter(x=>x.pass).length,failed:checks.filter(x=>!x.pass).length,total:checks.length,shell_sha256:sha(fs.readFileSync(path.join(root,'views/shell.php'))),scope:'Native PHP renders the actual shell and isolated copies with changed asset bytes. Does not claim a real browser cache or deployed proxy test.',checks};
fs.writeFileSync(path.join(root,'tests/ui/asset-versions-results.json'),JSON.stringify(result,null,2)+'\n');
console.log(JSON.stringify({passed:result.passed,failed:result.failed,total:result.total,shell_sha256:result.shell_sha256}));
process.exitCode=result.failed?1:0;
