'use strict';

// Generate a small, self-contained WordprocessingML package in the signed-in browser.
const agreementWord=(()=>{
 const encode=s=>new TextEncoder().encode(s);
 const xml=s=>String(s).replace(/[^\u0009\u000a\u000d\u0020-\ud7ff\ue000-\ufffd\u{10000}-\u{10ffff}]/gu,'')
  .replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
 const declaration='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
 const ns='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
 const rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
 const mime='application/vnd.openxmlformats-officedocument.wordprocessingml.document';
 const navy='11113B',orange='B84D06',slate='525979';
 // ZIP store method. Every filename is a fixed ASCII package part.
 function zip(parts){
  const short=n=>[n&255,(n>>>8)&255],long=n=>[...short(n),...short(n>>>16)];
  const local=[],central=[];
  let start=0;
  for(const [path,source] of Object.entries(parts)){
   const name=encode(path),body=encode(declaration+source);
   let crc=-1;
   for(const b of body){
    crc^=b;
    for(let i=0;i<8;i++)crc=(crc>>>1)^((crc&1)?0xedb88320:0);
   }
   const info=[20,0,0,0,0,0,0,0,33,0,...long(~crc),...long(body.length),...long(body.length),...short(name.length),0,0];
   const header=new Uint8Array([80,75,3,4,...info]);
   local.push(header,name,body);
   central.push(80,75,1,2,20,0,...info,0,0,0,0,0,0,0,0,0,0,...long(start),...name);
   start+=header.length+name.length+body.length;
  }
  const count=short(Object.keys(parts).length);
  const end=new Uint8Array([80,75,5,6,0,0,0,0,...count,...count,...long(central.length),...long(start),0,0]);
  return new Blob([...local,new Uint8Array(central),end],{type:mime});
 }
 const props=(size,color,bold)=>(bold?'<w:b/>':'')+(color?'<w:color w:val="'+color+'"/>':'')+(size?'<w:sz w:val="'+size+'"/>':'');
 const run=(s,size,color,bold=false)=>'<w:r><w:rPr>'+props(size,color,bold)+'</w:rPr>'+
   xml(s).split(/\r?\n/).map(v=>'<w:t xml:space="preserve">'+v+'</w:t>').join('<w:br/>')+'</w:r>';
 const p=(body,options='')=>'<w:p><w:pPr>'+options+'</w:pPr>'+body+'</w:p>';
 const style=id=>'<w:pStyle w:val="'+id+'"/>';
 const gap=(before,after,line=262)=>'<w:spacing w:before="'+before+'" w:after="'+after+'" w:line="'+line+'" w:lineRule="auto"/>';
 const styles='<w:styles xmlns:w="'+ns+'">'+
  '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/>'+
  '<w:pPr><w:widowControl/>'+gap(0,100)+'</w:pPr><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>'+
  props(22,'222841',false)+'<w:lang w:val="nb-NO"/></w:rPr></w:style>'+
  ['Title','Heading1'].map((id,i)=>'<w:style w:type="paragraph" w:styleId="'+id+'"><w:name w:val="'+(i?'heading 1':'Title')+
  '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/><w:keepLines/>'+
  gap(i?155:0,i?75:140,246)+(i?'<w:outlineLvl w:val="0"/>':'')+'</w:pPr><w:rPr>'+props(i?28:40,navy,true)+'</w:rPr></w:style>').join('')+'</w:styles>';
 function band(lines){
  const margin=['top','left','bottom','right'].map(side=>'<w:'+side+' w:w="'+(side==='top'||side==='bottom'?90:145)+'" w:type="dxa"/>').join('');
  return '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblCellMar>'+margin+
   '</w:tblCellMar></w:tblPr><w:tblGrid><w:gridCol w:w="9638"/></w:tblGrid>'+
   lines.map((line,i)=>'<w:tr><w:trPr><w:cantSplit/></w:trPr><w:tc><w:tcPr><w:tcW w:w="9638" w:type="dxa"/>'+
   '<w:shd w:val="clear" w:fill="'+(i?'F8F9FD':'F0F2FA')+'"/></w:tcPr>'+p(run(line,21,navy,lines.length===1),gap(0,0))+'</w:tc></w:tr>').join('')+'</w:tbl>';
 }
 const border=(side,color,width)=>'<w:pBdr><w:'+side+' w:val="single" w:sz="'+width+'" w:space="6" w:color="'+color+'"/></w:pBdr>';
 const tab='<w:r><w:tab/></w:r>',rightTab='<w:tabs><w:tab w:val="right" w:pos="9638"/></w:tabs>';
 const field=id=>'<w:fldSimple w:instr="'+id+'">'+run(id==='PAGE'?'1':'3',18,slate)+'</w:fldSimple>';
 function packageParts(body,ref,status){
  const types={document:'document.main',styles:'styles',header1:'header',footer1:'footer'};
  const relations=links=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'+
   Object.entries(links).map(([key,target])=>'<Relationship Id="r'+key+'" Type="'+rel+'/'+key+'" Target="'+target+'"/>').join('')+'</Relationships>';
  const section='<w:sectPr><w:headerReference w:type="default" r:id="rheader"/><w:footerReference w:type="default" r:id="rfooter"/>'+
   '<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1160" w:right="1134" w:bottom="1080" w:left="1134" w:header="540" w:footer="490" w:gutter="0"/></w:sectPr>';
  return {
   '[Content_Types].xml':'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'+
    '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'+
    Object.entries(types).map(([part,kind])=>'<Override PartName="/word/'+part+'.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.'+kind+'+xml"/>').join('')+'</Types>',
   '_rels/.rels':relations({officeDocument:'word/document.xml'}),
   'word/_rels/document.xml.rels':relations({styles:'styles.xml',header:'header1.xml',footer:'footer1.xml'}),
   'word/styles.xml':styles,
   'word/header1.xml':'<w:hdr xmlns:w="'+ns+'">'+p(run('ALOHINS WEBZ',18,navy,true)+run('    /    '+ref,18,slate,true)+tab+run(status,18,slate,true),border('bottom','FF8A22',9)+rightTab+gap(0,0))+'</w:hdr>',
   'word/footer1.xml':'<w:ftr xmlns:w="'+ns+'">'+p(run('Oppdragsavtale for nettside',18,slate)+tab+run('Side ',18,slate)+field('PAGE')+run(' av ',18,slate)+field('NUMPAGES'),border('top','DADEEF',5)+rightTab+gap(0,0))+'</w:ftr>',
   'word/document.xml':'<w:document xmlns:w="'+ns+'" xmlns:r="'+rel+'"><w:body>'+body+section+'</w:body></w:document>'
  };
 }
 // Work from the exact text already displayed, including the selected price and payment schedule.
 function build(sheets,ref,ready,copy=false){
  let body='',count=0;
  for(const [i,sheet] of [...sheets].entries()){
   const compact=i===2;
   const parties=[];
   let section=0;
   for(const e of sheet.children){
    const t=e.textContent;
    if(e.tagName==='SMALL')continue;
    if(e.tagName==='H2'){
     body+=p(run(t),style('Title')+(i?'<w:pageBreakBefore/>':''));
    }else if(e.tagName==='H3'){
     section=++count;
     const n=e.querySelector('.section-number')?.textContent||'';
     body+=p(run(n,null,orange,true)+run(t.slice(n.length)),style('Heading1')+(compact?gap(110,55,240):''));
    }else if(e.tagName==='STRONG'){
     body+=band([t]);
    }else if(e.classList.contains('party')){
     parties.push(parties.length?t:t.replace(/ (\S+@\S+)/,'\n$1'));
     if(parties.length===2)body+=band(parties);
    }else{
     const focus=e.querySelector('.fixed-price');
     if(focus){
      // Preserve every word while aligning amounts at the right margin.
      const cut=t.indexOf('Fastpris ved ordinær lansering:');
      const prefix=t.slice(0,cut),amount=focus.textContent;
      const start=t.lastIndexOf(amount);
      const prior=prefix.match(/^Ordinær startpris (.+? kr\.) Rabatt (.+? kr\.) $/);
      if(cut>=0&&start>cut&&(prior||!prefix)){
       if(prior){
        body+=p(run('Ordinær startpris')+tab+run(prior[1]),rightTab+gap(0,40));
        body+=p(run('Rabatt')+tab+run(prior[2]),rightTab+gap(0,40));
       }
       body+=p(run(t.slice(cut,start).trimEnd(),24,navy,true)+tab+run(amount,26,orange,true)+
         run(t.slice(start+amount.length,start+amount.length+1),26,orange,true),rightTab+gap(40,60));
       body+=p(run(t.slice(start+amount.length+1).trimStart(),21,slate),gap(0,110));
      }else body+=p([...e.childNodes].map(n=>n===focus?run(n.textContent,24,orange,true):run(n.textContent)).join(''));
     }else if(section===3&&t.includes('\n')&&t.length<850&&t.split('\n').length<=10){
      body+=band(t.split('\n'));
     }else{
      const spacing=compact?gap(0,75,250):section===1||section===3?gap(95,115):gap(0,115,269);
      body+=p(run(t),spacing);
     }
    }
   }
  }
  if(sheets.length!==3||count!==12)throw Error('Oppdater avtalen før du laster ned Word-filen.');
  return zip(packageParts(body,ref,copy?'KOPI UTEN SIGNATURER':ready?'TIL ELEKTRONISK SIGNERING':'UTKAST'));
 }
 function download(record,ref,ready){
  const copy=ready&&['signed','archived'].includes(record.state);
  const file=build(document.querySelectorAll('#paper > .sheet'),ref,ready,copy);
  const a=document.createElement('a');
  const project=record.terms.project.replace(/[^\p{L}\p{M}\p{N}]+/gu,'-').slice(0,80).replace(/^-|-$/g,'')||'Nettside';
  a.download=project+'-Avtale-'+record.id+'-'+(copy?'kopi':ready?'til-signering':'utkast')+'.docx';
  a.href=URL.createObjectURL(file);
  document.body.append(a);
  try{a.click()}finally{a.remove();setTimeout(()=>URL.revokeObjectURL(a.href),60000)}
 }
 return {build,download};
})();
