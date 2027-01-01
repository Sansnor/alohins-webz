const home='https://alohins-webz.no/avtale/';
const keys=['project','domain','plan','regular','base','monthly','free','until','scope','migration'];
const atYearEnd=o=>o.settlement==='yearEnd';
const yearEndNote='Drift betales samlet ved utgangen av hvert kalenderår. Du betaler kun for levert drift etter gratisperioden. Ingen forskuddsbetaling.';
const yearEndText=o=>o.free?yearEndNote:yearEndNote.replace(' etter gratisperioden','');
function annualPayment(o){
 return [
  'Ved ordinær lansering faktureres kun utviklingen ('+price(o.base)+') med 14 dagers betalingsfrist.',
  'Drift Start er valgfritt og løper fra lansering. '+rate(o)+' '+yearEndText(o).replace('Du betaler','Kunden betaler')+' Fakturaer kan utstedes tidligere med forfall ved årsslutt.',
  'Ingen bindingstid eller oppstartsgebyr. '+(o.free?'Oppsigelse i gratisperioden er kostnadsfri. ':'')+'Når driften avsluttes, betaler kunden kun for levert drift som ikke allerede er betalt.'
 ];
}
function validate(o){
  const bad=()=>{throw Error('Kontroller priser, dato og tekstfelt.')};
  if(!o||Object.keys(o).length!==keys.length+(atYearEnd(o)?1:0)||keys.some(k=>!Object.hasOwn(o,k))) bad();
  for(const k of ['project','domain','plan','scope','migration','until']){
    const t=o[k];
    if(typeof t!=='string'||!t.trim()||t.length>(['scope','migration'].includes(k)?2000:100)||/[\u0000-\u0009\u000b-\u001f\u202a-\u202e\u2066-\u2069]/.test(t))bad();
  }
  for(const k of ['base','regular','monthly','free'])if(!Number.isSafeInteger(o[k])||o[k]<0||o[k]>10000000)bad();
  if(o.free>12||o.base>o.regular||!o.monthly||!o.base||!/^\d{4}-\d\d-\d\d$/.test(o.until)||new Date(o.until).toISOString().slice(0,10)!==o.until)bad();
  return o;
}
const price=n=>new Intl.NumberFormat('nb-NO').format(n)+' kr';
const total=(o,yes)=>o.base+(yes?(12-o.free)*o.monthly:0);
const rate=o=>o.free?(o.free===1?'Én måned':o.free+' måneder')+' gratis, deretter '+price(o.monthly)+'/mnd fra måned '+(o.free+1)+'.':price(o.monthly)+'/mnd fra lansering.';
const oslo=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Oslo',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
const displayDate=s=>new Intl.DateTimeFormat('nb-NO',{dateStyle:'long',timeZone:'Europe/Oslo'}).format(new Date(s));
const encode64=buf=>btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
function decode64(s){
  if(!/^[A-Za-z0-9_-]+$/.test(s))throw Error();
  const bytes=Uint8Array.from(atob(s.replace(/-/g,'+').replace(/_/g,'/')),c=>c.charCodeAt(0));
  if(encode64(bytes)!==s)throw Error();
  return bytes;
}
async function reference(o){
  const raw=new TextEncoder().encode(JSON.stringify((atYearEnd(o)?[...keys,'settlement']:keys).map(k=>o[k])));
  return 'AW-'+Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',raw)).slice(0,8),v=>v.toString(16).padStart(2,'0')).join('').toUpperCase();
}
async function readOffer(input){
  const v=input.trim().replace(/^https:\/\/(www\.)?alohins-webz\.no\/avtale\/#/,'').replace(/^#/,'');
  if(v.length>9000||v.split('.').length!==3)throw Error();
  const [version,data,sig]=v.split('.');
  if(version!=='v1')throw Error();
  const key=await crypto.subtle.importKey('jwk',publicKey,{name:'ECDSA',namedCurve:'P-256'},false,['verify']);
  if(!await crypto.subtle.verify({name:'ECDSA',hash:'SHA-256'},key,decode64(sig),new TextEncoder().encode('webz-v1.'+data)))throw Error();
  const stream=new Response(decode64(data)).body.pipeThrough(new DecompressionStream('gzip'));
  return validate(await new Response(stream).json());
}
function clauses(o,ref,yes,name,email){
  const selected=yes===null?'Ikke valgt':yes?'Ja, Drift Start':'Nei, egen drift';
  const cost=atYearEnd(o)?(yes?'Utvikling og 12 måneders sammenhengende drift koster til sammen '+price(total(o,true))+'. Driften betales separat ved årsslutt.':yes===false?'Det påløper ingen kostnader for Drift Start.':''):yes===null?'':('Første 12 måneder'+(yes?' ved sammenhengende drift':'')+' hos Alohins Webz utgjør '+price(total(o,yes))+'. Beløpet betales ikke samlet.');
  const out=[];
  function add(title,...parts){out.push({title,paragraphs:parts.filter(Boolean)})}
  add('1  Partene','Alohins Webz ved Oleg Alohin, org.nr. 929 381 467. Granveien 6, 7100 Rissa. post@alohins-webz.no / +47 46 64 78 51.',
    name?'Kunde: '+name+(email?' / '+email:'')+'.':'Kundens navn og e-post føres inn før signering.',
    'Eventuelt foretak og fakturaopplysninger bekreftes før fakturering. Domene: '+o.domain+'.');
  add('2  Pris for '+o.plan+' og valgfri drift','Prisen gjelder ved signering senest '+displayDate(o.until)+'. Etter denne datoen må prisen bekreftes skriftlig på nytt.',
    (o.base<o.regular?'Ordinær startpris '+price(o.regular)+'. Rabatt '+price(o.regular-o.base)+'. ':'')+'Fastpris ved ordinær lansering: '+price(o.base)+'. Det kommer ikke mva i tillegg.',
    'Valg: '+selected+'. '+cost,'Valgfri Drift Start: '+rate(o)+' Domene avtales separat. Uten Drift Start avtales også webhotell separat.');
  add('3  Sider og innhold ved lansering',o.scope,terms.scopeNote);
  add('4  Materiale og overføring',o.migration,'Nye funksjoner og arbeid utover avtalt omfang krever skriftlig enighet om pris på forhånd.');
  out.push(terms.sections[0]);
  add('6  Tidsplan','Frist for innhold og tilganger avtales skriftlig ved oppstart. Første utkast avtales når materialet er mottatt. Lanseringsdato avtales skriftlig med kunden.',terms.timelineNote);
  out.push(terms.sections[1]);
  if(atYearEnd(o)){
    add('8  Betaling og tillegg',...annualPayment(o),o.free?terms.separate:terms.separate.replace(', også i gratisperioden',''));
  }else add('8  Betaling og tillegg','Utviklingen faktureres ved ordinær lansering med 14 dagers betalingsfrist. Ved valg av Drift Start gjelder følgende fra lansering. '+rate(o)+' Ingen bindingstid eller oppstartsgebyr. '+(o.free?'Oppsigelse i gratisperioden er kostnadsfri. ':'')+'I betalingsperioden opphører abonnementet ved utløpet av betalt måned.',o.free?terms.separate:terms.separate.replace(', også i gratisperioden',''));
  out.push(...terms.sections.slice(2));
  return out;
}
