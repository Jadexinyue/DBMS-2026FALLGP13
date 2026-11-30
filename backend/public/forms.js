import {element,options} from "./ui.js";
import {submitWith} from "./common.js";
export function field(name,title,listOrType="text",value="") {
  const label=element("label",title),select=Array.isArray(listOrType),input=element(select?"select":"input");
  label.className="form-group";input.name=name;
  if(select) options(input,listOrType,false);else {input.type=listOrType;if(listOrType==="number"){input.step="any";input.min=0;}}
  if(value!=="")input.value=value;
  input.required=true;label.append(input);return label;
}
export function form(title,fields,save,box,work) {
  const f=element("form",undefined,"card stack"), body=element("div",undefined,"form-row"), btn=element("button",save,"btn btn-primary");
  btn.type="submit";body.append(...fields);f.append(element("h3",title),body,btn);
  submitWith(f,box,()=>work(Object.fromEntries(new FormData(f)),f));
  return f;
}
export function localDate(){const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,"0"),String(d.getDate()).padStart(2,"0")].join("-");}
