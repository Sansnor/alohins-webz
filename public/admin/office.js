'use strict';
if(window.self!==window.top)throw Error('Åpne siden i et eget vindu.');
if(location.hostname==='www.alohins-webz.no')location.replace('https://alohins-webz.no/admin/');
const labels={draft:'Utkast',active:'Lenke klar',sent:'Lenke sendt',replied:'Svar mottatt',ready:'PDF klar',signing:'Til signering',signed:'Signert',archived:'Arkivert',upload:'PDF lagret'};
const date=s=>new Date(s).toLocaleString('nb-NO',{timeZone:'Europe/Oslo',dateStyle:'short',timeStyle:'short'});
const label=b=>b?'Ja, Drift Start':'Nei, egen drift';
let rows=[],current=null,parentId=null,timer;
let dbx={};
const dropboxReturn=new URLSearchParams(location.search);
if(dropboxReturn.has('state'))history.replaceState(null,'',location.pathname);
const editor=$('editor');
const feedback=t=>text('feedback',t);
const requestedOffer=()=>location.hash.match(/^#avtale-([1-9][0-9]*)$/)?.[1];
let testMailbox='',sendingTests=false;
const tests=$('mailTests');
function clearTests(){
 if(tests.open)tests.close();
 $('testFrame').removeAttribute('src');
 for(const id of ['testProject','testNote','testResult'])text(id,'');
}
function showTest(){
 const role=$('testRole').value;
 const query=new URLSearchParams({id:current.id,preview:role,drift:$('testDrift').value});
 $('testFrame').src='./api.php?'+query;
 text('testResult','');
}
function testControls(){
 for(const id of ['sendOne','sendBoth'])$(id).disabled=sendingTests||!testMailbox;
 for(const id of ['testRole','testDrift'])$(id).disabled=sendingTests;
}
function openTests(){
 if(!current||sendingTests)return;
 text('testProject','#'+current.id+' · '+current.terms.project+' · '+current.name);
 text('testNote',testMailbox?'Testene går bare til '+testMailbox+'. Kunden får ingen e-post, og avtalen endres ikke.':'Forhåndsvisning er tilgjengelig. Eierens e-postadresse er ikke konfigurert.');
 $('testDrift').value=(current.choice==null?current.reply?.choice:!!Number(current.choice))===false?'no':'yes';
 $('testRole').value='owner';
 testControls();
 tests.showModal();
 showTest();
}
async function sendTests(both){
 if(!current||!tests.open||!testMailbox||sendingTests)return;
 const record=current,mode=both?'both':$('testRole').value;
 sendingTests=true;
 testControls();
 text('testResult','Sender …');
 try{
  const {sent}=await api('testMail',{id:Number(record.id),mode,choice:$('testDrift').value==='yes'});
  const result=[];
  for(const [role,title] of [['owner','Ditt varsel'],['customer','Kundens bekreftelse']]){
   if(mode===role||both)result.push(title+(sent[role]?' sendt til deg.':' kunne ikke sendes.'));
  }
  if(tests.open&&record===current)text('testResult',result.join(' '));
  else if(!$('office').hidden)feedback(record.terms.project+' · '+result.join(' '));
 }catch(err){
  if(tests.open)text('testResult','Kunne ikke bekrefte sendingen. Sjekk innboksen før du prøver igjen.');
  else feedback(err.message);
 }finally{sendingTests=false;testControls()}
}
$('testRole').onchange=$('testDrift').onchange=showTest;
$('testNarrow').onchange=()=>$('testFrame').classList.toggle('narrow',$('testNarrow').checked);
$('testClose').onclick=()=>tests.close();
tests.onclose=()=>{if(!tests.open)clearTests()};
$('sendOne').onclick=()=>sendTests(false);
$('sendBoth').onclick=()=>sendTests(true);
function clearRequest(){if(requestedOffer())history.replaceState(null,'',location.pathname)}
window.addEventListener('hashchange',()=>{if(requestedOffer()&&!$('office').hidden)run(()=>refresh(requestedOffer()))()});
function login(){
 clearTests();testMailbox='';$('testFrame').classList.remove('narrow');
 clearTimeout(timer);timer=null;rows=[];current=null;parentId=null;
 $('office').hidden=$('logout').hidden=true;
 $('login').hidden=$('request').hidden=false;$('verify').hidden=true;
 for(const f of document.forms)f.reset();
 for(const k of ['cards','paper','who','title','history','response','documents','buttons','previousId','cost','rateInfo','key'])$(k).replaceChildren();
 $('visit').removeAttribute('href');$('link').value=$('search').value='';
}
async function api(action,data={},pdf=null){
 const opts={method:'POST',cache:'no-store',redirect:'error',headers:{'X-Webz':'1'}};
 if(pdf){const body=new FormData();for(const [k,v] of Object.entries({action,...data,pdf}))body.append(k,v);opts.body=body}
 else{opts.headers['Content-Type']='application/json';opts.body=JSON.stringify({action,...data})}
 const r=await fetch('./api.php',opts);
 if(r.status===401&&action!=='verify'){login();throw Error('Logg inn for å fortsette.')}
 if(!r.ok)throw Error(({401:'Ugyldig eller utløpt kode.',409:'Kontroller status og prisfrist. Oppdater oversikten.',422:'Kontroller feltene og eventuelle PDF-vedlegg.',429:'Vent minst ett minutt før du ber om en ny kode. Maks seks per time.'})[r.status]||'Tjenesten er utilgjengelig. Prøv igjen senere.');
 if(action==='download')return r.blob();
 const value=await r.json();if(!value.ok)throw Error('Prøv igjen.');return value;
}
function run(fn){
 return async e=>{
  e?.preventDefault();const b=e?.submitter||e?.currentTarget;
  if(b?.tagName==='BUTTON')b.disabled=true;
  feedback('');
  try{await fn()}catch(err){feedback(err.message||'Kunne ikke fullføre.')}
  finally{if(b?.tagName==='BUTTON')b.disabled=false}
 };
}
$('request').onsubmit=run(async()=>{
 await api('request',{email:$('request').elements.email.value.trim()});
 $('request').hidden=true;$('verify').hidden=false;$('verify').elements.code.focus()
});
$('back').onclick=login;
$('verify').onsubmit=run(async()=>{
 await api('verify',{code:$('verify').elements.code.value.trim()});$('verify').reset();$('request').reset();
 await refresh();
});
$('logout').onclick=run(async()=>{await api('logout');location.replace('/admin/')});
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload()});
function screen(id){
 clearTests();
 $('overview').hidden=!!id;$('work').hidden=!id;
 for(const k of ['editor','record'])$(k).hidden=k!==id;
 $('paper').replaceChildren();feedback('');window.scrollTo(0,0)
}
function cards(){
 const box=$('cards');box.replaceChildren();
 const q=$('search').value.toLowerCase().trim(),filter=$('filter').value;
 for(const r of rows){
  if(filter?r.state!==filter:r.state==='archived')continue;
  if(![r.name,r.email,r.terms.project,r.terms.domain,'#'+r.id].join(' ').toLowerCase().includes(q))continue;
  const b=node(box,'button');
  node(b,'b','#'+r.id+' · '+r.terms.project);node(b,'span',r.name);node(b,'strong',labels[r.state]);node(b,'span',price(r.terms.base));
  b.onclick=run(()=>detail(r));
 }
 if(!box.children.length)node(box,'p',rows.length?'Ingen treff.':'Ingen avtaler ennå. Velg «Ny avtale» for å starte.');
}
for(const [k,v] of Object.entries(labels))if(!['upload','archived'].includes(k))$('filter').add(new Option(v,k));
$('search').oninput=$('filter').onchange=cards;
function overview(){clearRequest();current=null;screen('');cards()}
async function refresh(id=requestedOffer()){
 const data=await api('list');rows=data.rows;
 testMailbox=data.testMailbox||'';
 dbx=data.dropbox||{};
 text('dbxState',dbx.unavailable?'Ikke tilgjengelig':dbx.connected?'Tilkoblet':'Ikke tilkoblet');
 $('dbxSetup').hidden=!!(dbx.connected||dbx.unavailable);$('dbxOff').hidden=!dbx.connected;
 text('dbxHint',dbx.connected?'Dropbox bruker prosjektnavnet som mappenavn. Eksisterende mapper beholdes.':'Dropbox er ikke tilkoblet. Du kan lagre avtalen likevel.');
 $('office').hidden=$('logout').hidden=false;$('login').hidden=true;
 if(!timer)timer=setTimeout(()=>location.reload(),3600000);
 text('count',new Set(rows.map(r=>r.email)).size+' kunder / '+rows.length+' avtaler');
 text('notifyState',data.notifications?'Ved nye svar får du et varsel og kunden en bekreftelse på e-post.':'E-postvarsler til eieren er ikke konfigurert.');
 const r=rows.find(r=>r.id==id);if(r)await detail(r);else overview()
}
$('home').onclick=overview;$('refresh').onclick=run(()=>refresh(current?.id));
function populate(o){editor.elements.annual.checked=atYearEnd(o);for(const k of keys)editor.elements[k].value=o[k]??'';estimate()}
function edit(r){
 parentId=r?.id;current=null;screen('editor');editor.reset();editor.querySelector('details').open=false;
 editor.elements.client.value=r?.name||'';editor.elements.address.value=r?.email||'';
 populate(r?.terms||{plan:'Enkel',regular:8900,base:8900,monthly:349,free:0});
}
$('new').onclick=()=>edit();$('version').onclick=()=>edit(current);
$('restore').onclick=run(async()=>{
 let o;try{o=await readOffer($('previous').value)}catch{throw Error('Den gamle lenken kunne ikke bekreftes.')}
 populate(o);$('previous').value='';feedback('Tilbud hentet · '+await reference(o)+'. Kontroller navn og e-post før lagring.');
});
function values(){
 const o=editor.elements.annual.checked?{settlement:'yearEnd'}:{};for(const k of keys){const el=editor.elements[k];o[k]=el.type==='number'?el.valueAsNumber:el.value.trim()}return o;
}
function estimate(){const o=values();text('estimate',isFinite(total(o,true))?price(total(o,true))+' første år med drift':'')}
editor.oninput=estimate;
editor.onsubmit=run(async()=>{
 const t=validate(values());
 const {id,folderState}=await api('create',{id:parentId,terms:t,name:editor.elements.client.value.trim(),email:editor.elements.address.value.trim()});
 editor.reset();await refresh(id);
 if(folderState==='retry')feedback('Avtalen er lagret. Dropbox svarte ikke. Prøv mappeknappen på nytt.');
});
function params(){return {id:current.id,state:current.state,settlement:current.terms.settlement,revision:current.events.some(e=>e.event==='scopeUpdated')?1:undefined}}
async function move(next,extra={}){
 const {id}=await api('transition',{...params(),next,...extra});await refresh(id)
}
$('copy').onclick=run(async()=>{try{await navigator.clipboard.writeText($('link').value);feedback('Lenke kopiert.')}catch{$('link').select();feedback('Kopier den markerte lenken.')}});
$('archive').onclick=run(()=>{if(confirm('Arkiver denne avtalen og steng eventuell kundelenke?'))return move('archived')});
$('prepare').onclick=run(()=>{
 if(!$('verified').checked||!$('choice').value)throw Error('Bekreft først kundens valg og opplysninger.');
 return move('ready',{verified:true,choice:$('choice').value==='yes'})
});
$('upload').onsubmit=run(async()=>{
 const pdf=$('pdf').files[0];if(!pdf||pdf.size>5242880)throw Error('Velg en PDF på inntil 5 MB.');
 const {id}=await api('upload',params(),pdf);await refresh(id)
});
async function detail(r){
 clearRequest();current=r;screen('record');const o=r.terms,state=r.state,ref=await reference(o);
 if(current!==r)return;
 const yes=r.choice==null?r.reply?.choice??null:!!Number(r.choice);
 const ready=r.choice!=null,expired=o.until<oslo();
 text('state','#'+r.id+' / '+labels[state]);text('title',o.project);text('who',r.name+' · '+r.email);
 text('key',ref+' · '+(expired?'Prisfrist utløpt ':'Prisfrist ')+displayDate(o.until));
 showFolder(r);
 text('cost',o.plan+' · '+price(o.base)+' ved lansering');
 text('rateInfo',rate(o)+(atYearEnd(o)?' '+yearEndText(o):'')+' Med drift i 12 måneder blir samlet pris '+price(total(o,true))+'.');
 text('response',r.reply?'Svar fra '+r.reply.name+' · '+r.reply.email+' · '+label(yes)+'. Svaret er ikke en signatur.':ready?'Kontrollert manuelt · '+label(yes):'');
 const delivery={pending:'venter på sending',sending:'under behandling',sent:'overlevert til e-posttjenesten',failed:'kunne ikke sendes'};
 text('noticeStatus',[r.notice&&'Varsel til deg: '+delivery[r.notice],r.receipt&&'Bekreftelse til kunden: '+delivery[r.receipt]].filter(Boolean).join(' · '));
 $('share').hidden=!r.link||state==='replied'||expired;
 $('link').value=r.link?home+'#v2.'+r.link:'';
 if(r.link)$('visit').href=$('link').value;else $('visit').removeAttribute('href');
 $('buttons').replaceChildren();
 const button=(t,fn)=>{const b=node($('buttons'),'button',t);b.onclick=run(fn);return b};
 const mailButton=button('Test e-post',openTests);
 mailButton.className='secondary';
 mailButton.setAttribute('aria-haspopup','dialog');
 if(!expired&&['draft','active'].includes(state)&&r.docs.length===0){
  const annual=atYearEnd(o),next=annual?'monthly':'yearEnd';
  button(annual?'Bytt til månedlig betaling':'Velg betaling ved årsslutt',async()=>{
   if(!confirm('Endre betalingsvilkårene for '+o.project+' til '+(annual?'månedlig betaling':'etterskuddsbetaling ved årsslutt')+'? Bruk bare før lenken er sendt. Ingen melding sendes.'))return;
   const {id}=await api('settlement',{...params(),next});await refresh(id);
  }).className='secondary';
 }
 if(!expired&&state==='draft')button('Aktiver kundelenke',()=>move('active'));
 if(!expired&&state==='active')button('Merk lenke som sendt',()=>move('sent'));
 if(!expired&&state==='ready')button('Merk som sendt via Posten',()=>{if(confirm('Har du allerede sendt PDF-en via Posten?'))return move('signing')});
 if(state==='signing'&&r.docs.some(d=>d.kind==='signing'))button('Merk som signert',()=>{if(confirm('Har du kontrollert begge signaturene i den opplastede PDF-en fra Posten?'))return move('signed')});
 button(ready?'Skriv ut / lagre PDF':'Skriv ut utkast',()=>window.print()).className='secondary';
 button('Last ned Word',()=>{
  if(current!==r)throw Error('Åpne avtalen på nytt.');
  agreementWord.download(r,ref,ready);
  feedback('Word-filen er en redigerbar kopi. Endringer i filen påvirker ikke avtalen på nettsiden.');
 }).className='secondary';
 $('review').hidden=ready||expired||state==='archived';$('choice').disabled=!!r.reply;
 $('choice').value=yes===null?'':yes?'yes':'no';$('verified').checked=false;
 $('sign').hidden=!['ready','signing'].includes(state);
 $('archive').hidden=state==='archived';$('upload').reset();
 text('fileLabel',state==='signing'?'Last opp signert PDF fra Posten (maks 5 MB)':'Legg ved PDF (maks 5 MB)');
 $('history').replaceChildren();for(const h of r.events)node($('history'),'li',date(h.at)+' · '+({scopeUpdated:'Leveransen er presisert · samme pris og kundelenke',yearEnd:'Drift betales ved årsslutt',monthly:'Drift betales månedlig'}[h.event]||labels[h.event]));
 text('previousId',r.previous?'Basert på avtale #'+r.previous:'');
 const docs=$('documents');docs.replaceChildren();
 for(const d of r.docs){
  const b=node(docs,'button','↓ PDF '+d.id+' · '+date(d.at)+' · '+labels[d.kind]);b.className='secondary';
  b.onclick=run(async()=>{const file=await api('download',{id:d.id});const a=document.createElement('a');a.href=URL.createObjectURL(file);a.download='avtale-'+r.id+'-'+d.id+'.pdf';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),30000)})
 }
 paper(o,ref,yes,r.name,r.email,ready);
}
function showFolder(r){
 const messages={created:'Dropbox · Mappe opprettet',existing:'Dropbox · Eksisterende mappe',
  retry:'Dropbox svarte ikke. Kontroller tilkoblingen og prøv igjen.',
  invalid:'Prosjektnavnet kan ikke brukes som mappenavn i Dropbox.',
  conflict:'Navnekonflikt i Dropbox. Sjekk prosjektmappen før du prøver igjen.'};
 const ready=!!r.folderPath;
 $('folderInfo').hidden=!dbx.connected&&!r.folderState;
 text('folderText',messages[r.folderState]||'Ingen registrert prosjektmappe i Dropbox.');
 $('folderLink').hidden=!ready;
 $('folderLink').onclick=null;
 if(ready)$('folderLink').onclick=()=>window.open('https://www.dropbox.com/home'+r.folderPath.split('/').map(encodeURIComponent).join('/'),'_blank','noopener,noreferrer');
 $('folderRetry').hidden=ready||!dbx.connected||r.folderState==='invalid'||r.state==='archived';
}
$('dbxSetup').onsubmit=run(async()=>{
 const {url}=await api('dropboxStart',{app:$('dbxSetup').elements.app.value.trim(),root:$('dbxSetup').elements.root.value.trim()});
 if(new URL(url).origin!=='https://www.dropbox.com')throw Error('Ugyldig adresse.');
 location.assign(url);
});
$('dbxOff').onclick=run(async()=>{
 if(!confirm('Stopp automatisk oppretting og fjern tilkoblingen fra dette nettstedet? Mapper og avtaler beholdes.'))return;
 await api('dropboxOff');await refresh();
 feedback('Dropbox er koblet fra. Du kan også fjerne appens tilgang i Dropbox.');
});
$('folderRetry').onclick=run(async()=>{
 const id=current.id;
 await api('dropboxSync',{id});
 if(current?.id===id)await refresh(id);
});
async function beginOffice(){
 let notice='';
 if(dropboxReturn.has('state')){
  if(dropboxReturn.has('code')){
   try{
    await api('dropboxFinish',{code:dropboxReturn.get('code'),state:dropboxReturn.get('state')});
    notice='Dropbox er tilkoblet. Nye avtaler får en prosjektmappe ved lagring.';
   }catch{notice='Kunne ikke koble til Dropbox. Kontroller appen, tilgangen til !WEB Projects og innloggingen.'}
  }else notice='Tilkobling til Dropbox ble avbrutt.';
  dropboxReturn.delete('code');dropboxReturn.delete('state');
 }
 await refresh();
 if(notice){$('dbxSettings').open=true;feedback(notice)}
}
beginOffice().catch(err=>{login();if(!err.message.startsWith('Logg inn'))feedback(err.message)});

