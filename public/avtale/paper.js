const $=id=>document.getElementById(id);
const text=(id,t)=>$(id).textContent=t;
function node(parent,tag,value=''){
 const n=document.createElement(tag);n.textContent=value;parent.append(n);return n;
}
function paper(o,ref,yes,name,email,ready=false){
 const box=$('paper');box.replaceChildren();
 const list=clauses(o,ref,yes,name,email);
 for(const [i,group] of [list.slice(0,3),list.slice(3,7),list.slice(7)].entries()){
   const page=node(box,'section');page.className='sheet';
   node(page,'small','ALOHINS WEBZ    /    '+ref+'    /    '+(ready?'TIL ELEKTRONISK SIGNERING':'UTKAST')+'    /    Del '+(i+1)+' av 3');
   node(page,'h2',['Avtale om nettsiden '+o.project,'Innhold, fremdrift og godkjenning','Betaling, ansvar og signering'][i]);
   for(const c of group){
     const h=node(page,'h3');
     const number=c.title.match(/^\d+/)?.[0]||'';
     node(h,'span',number).className='section-number';
     h.append(c.title.slice(number.length));
     for(const [j,t] of c.paragraphs.entries()){
       const p=node(page,'p',t);
       if(number==='1'&&j<2)p.className='party';
       if(number==='2'&&j===1){
         const amount=price(o.base),start=t.lastIndexOf(amount);
         if(start>=0){
           p.textContent=t.slice(0,start);
           node(p,'b',amount).className='fixed-price';
           p.append(t.slice(start+amount.length));
         }
       }
     }
   }
   if(i===2)node(page,'strong',ready?'Oleg Alohin for Alohins Webz    /    '+name:'Ingen signatur er avgitt. Endelig PDF sendes separat via Posten Signering.');
 }
}
