import {api,byId,button,element,notice} from "./common.js";
export {api,byId,button,element,notice};
export const money = value => "$"+Number(value||0).toFixed(2);
export function lookupNumber(value) {
  const text=value.trim();
  if(!text)return "";
  if(!/^#?\d{1,10}$/.test(text))return null;
  const id=Number(text.replace(/^#/,""));
  return id>0 && id<=2147483647?String(id):null;
}
export function rows(id, records, empty="No matching records.") {
  const body=typeof id==="string"?byId(id):id;
  body.replaceChildren();
  for (const record of records) {
    const row=body.insertRow();
    for (const value of record) {
      const cell=row.insertCell();
      if (value instanceof Node) cell.append(value);
      else cell.textContent=value??"—";
    }
  }
  if (!records.length) {const cell=body.insertRow().insertCell(); cell.colSpan=body.closest("table")?.tHead?.rows[0]?.cells.length||1; cell.textContent=empty;}
}
export function feedback(container=document.querySelector("main")) {
  const box=element("div"); box.setAttribute("aria-live","polite"); container.prepend(box); return box;
}
export function controls(...items) {const group=element("div",undefined,"row"); group.append(...items); return group;}
export function dishThumb(id,name,hasImage,version="") {
  if (!hasImage) return null;
  const img=element("img",undefined,"dish-thumb");
  img.src="dish-image.php?id="+id+(version?"&v="+version:"");
  img.alt=name||"";
  img.loading="lazy";
  img.onerror=()=>img.remove();
  return img;
}
export function options(select,list,keep=true) {
  const value=select.value;
  select.replaceChildren(...list.map(([id,label])=>new Option(label,id)));
  if (keep && [...select.options].some(o=>o.value===value)) select.value=value;
}
export function taskButton(label,work,box,classes="btn btn-sm btn-secondary") {
  const btn=button(label,async()=>{
    if(btn.disabled) return;
    btn.disabled=true;
    try {await work();} catch(e){notice(box,"danger",e.message);} finally {btn.disabled=false;}
  },classes); return btn;
}
export function pager(parent,change) {
  const previous=button("Previous",()=>change(-1)), next=button("Next",()=>change(1)), label=element("span");
  parent.append(controls(previous,label,next));
  return (page,more)=>{previous.disabled=page<=1;next.disabled=!more;label.textContent="Page "+page;};
}
export function refreshOnFocus(reload,ms=7000) {
  const refresh=()=>{if(!document.hidden)reload().catch(e=>console.warn(e.message));};
  window.addEventListener("focus",refresh); window.setInterval(refresh,ms);
}
