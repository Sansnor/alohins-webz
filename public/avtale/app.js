'use strict';
let token=null,revision,offer,ref,choice=null,busy=false,done=false;
const form=$('reply');
function stale(){return offer.until<oslo()}
function render(){
 const o=offer;
 const rows=$('rows');rows.replaceChildren();
 const row=(a,b)=>{const r=node(rows,'div');node(r,'span',a);node(r,'b',b)};
 if(o.base<o.regular){row('Ordinær pris',price(o.regular));row('Rabatt','−'+price(o.regular-o.base))}
 const annual=atYearEnd(o);
 $('settlement').hidden=!annual||choice===false;
 if(annual){
  text('priceLabel','Ved lansering');
  text('launch','Kun utvikling. Betalingsfrist 14 dager.');
  text('driftPrice',rate(o));
  text('payWhen',yearEndText(o)+' Ved oppsigelse gjøres det opp når driften avsluttes.');
 }
 if(annual&&choice===true){
  row('Drift i de første 12 månedene',price(total(o,true)-o.base));
 }else if(choice===true){
  if(o.free)row(o.free===1?'Første måned':'Måned 1–'+o.free,'0 kr');
  row('Fra måned '+(o.free+1),price(o.monthly)+'/mnd');
 }else row('Drift Start',choice===null?'Velg drift':'Ikke valgt');
 row(annual?'Totalt første 12 måneder':'Første 12 måneder',choice===null?'–':price(total(o,choice)));
 text('note',choice===null?'Velg drift for å se samlet pris.':choice&&annual?'Summen gjelder 12 måneder fra lansering. Beløpet for drift ved første årsskifte avhenger av lanseringsdatoen.':choice?'Ved sammenhengende drift. Du betaler måned for måned etter eventuell gratisperiode.':'Kun utvikling. Webhotell og domene avtales separat.');
 paper(o,ref,choice,form.elements.name.value.trim(),form.elements.email.value.trim());
 $('submit').disabled=busy||done||stale();
 if(stale())text('status','Prisfristen er passert. Be Oleg bekrefte prisen skriftlig før du går videre.');
}
async function displayOffer(parsed){
  offer=parsed;ref=await reference(offer);
  form.reset();$('invite').value='';
  text('ref',offer.plan+'   /   '+ref);text('project',offer.project);
  text('info',offer.domain+'   /   Pris ved signering senest '+displayDate(offer.until));
  text('rate',rate(offer)+(atYearEnd(offer)?' Du betaler etterskuddsvis ved årsslutt.':''));text('base',price(offer.base));render();
  $('start').hidden=true;$('offer').hidden=false;
}
async function requestOffer(action,fields={}){
 const r=await fetch('/admin/api.php',{method:'POST',cache:'no-store',redirect:'error',credentials:'omit',headers:{'X-Webz':'1','Content-Type':'application/json'},body:JSON.stringify({action,token,...fields})});
 if(!r.ok)throw Error(String(r.status));
 return r.json();
}
async function openOffer(input){
 try{
  const m=input.trim().match(/^(?:https:\/\/(?:www\.)?alohins-webz\.no\/avtale\/)?#?v2\.([0-9a-f]{64})$/);
  token=m?m[1]:null;
  const data=token?await requestOffer('open'):null;
  if(data?.answered){text('error','Et svar er allerede registrert. Kontakt Oleg hvis du vil endre valget.');return}
  const parsed=data?validate(data.offer):await readOffer(input);
  revision=data?.changes?1:undefined;
  $('changes').hidden=!revision;
  const list=$('changeList');list.replaceChildren();
  for(const [i,[title,description]] of Object.entries(data?.changes||{}).entries()){
    const item=node(list,'div');
    node(item,'h3',title);node(item,'p',description+(i===0?' Nettbetaling og automatisk timebestilling inngår ikke.':''));
  }
  await displayOffer(parsed);
 }catch{text('error','Lenken kunne ikke bekreftes. Bruk hele lenken fra Oleg i en oppdatert nettleser, eller be om en ny.')}
}
$('open').onsubmit=e=>{e.preventDefault();openOffer($('invite').value)};
form.oninput=()=>{
 choice=form.elements.drift.value===''?null:form.elements.drift.value==='yes';
 $('manual').hidden=true;if(!busy)text('status','');render();
};
form.onchange=e=>{if(e.target.name==='drift')$('confirm').checked=false};
$('read').onclick=e=>{e.preventDefault();$('details').open=true;$('details').scrollIntoView()};
$('print').onclick=()=>{$('details').open=true;window.print()};
window.onbeforeprint=()=>{$('details').open=true};
form.onsubmit=async e=>{
 e.preventDefault();
 if(!offer||busy||done||choice===null||!form.reportValidity()||stale()){if(offer)render();return}
 const data=new FormData(form),name=data.get('name').trim(),email=data.get('email').trim();
 if(!name){text('status','Fyll ut navnet ditt.');return}
 const answer=choice?'Ja, Drift Start':'Nei, egen drift';
 const message=['Driftsvalg før signering. Kontroller avsender og referanse mot originaltilbudet.',ref,offer.project,answer,'Fastpris '+price(offer.base),choice?rate(offer)+(atYearEnd(offer)?' '+yearEndText(offer):''):'Eget webhotell avtales.','Første 12 måneder hos Alohins Webz: '+price(total(offer,choice)), 'Ingen signatur er avgitt.'].join('\n');
 const body=new URLSearchParams({name,email,message});
 busy=true;for(const el of form.elements)el.disabled=true;
 text('status','Sender valget …');
 try{
  if(token){
   if(!(await requestOffer('reply',{name,email,choice,revision,settlement:offer.settlement,read:$('confirm').checked})).ok)throw Error();
  }else{
  const res=await fetch('/kontakt.php',{method:'POST',headers:{Accept:'application/json'},body,credentials:'omit',redirect:'error',signal:AbortSignal.timeout(15000)});
  if(!res.ok||(await res.json()).ok!==true)throw Error();
  }
  done=true;form.hidden=true;$('manual').hidden=true;text('status','');
  text('sentChoice',answer+' · '+ref);
  if(token)node($('sentChoice'),'span',' Vi sender en bekreftelse til '+email+'.');
  $('sent').hidden=false;$('sent').focus();
 }catch(err){
  if(err.message==='412'){text('status','Avtaleutkastet er oppdatert. Åpne lenken fra Oleg på nytt og les vilkårene før du svarer.');return}
  if(err.message==='409'){text('status','Kontroller at du bruker samme e-postadresse som i tilbudet. Hvis du har svart tidligere, kontakt Oleg.');return}
  text('status','Vi kunne ikke bekrefte sendingen. Ta kontakt med Oleg og oppgi '+ref+'.');
  $('manual').href='mailto:post@alohins-webz.no?subject='+encodeURIComponent('Driftsvalg '+ref)+'&body='+encodeURIComponent(message+'\n'+name+'\n'+email);
  $('manual').hidden=false;
 }finally{busy=false;if(!done){for(const el of form.elements)el.disabled=false;render()}}
};
if(location.hash.length>1){const v=location.hash;try{history.replaceState(null,'',location.pathname)}catch{}openOffer(v)}
window.addEventListener('hashchange',()=>{if(/^#v[12][.]/.test(location.hash))location.reload()});
