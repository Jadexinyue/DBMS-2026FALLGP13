import {byId,button,element,failPage,link,shell,api} from "./common.js";
import {money} from "./ui.js";
async function start(){
  const [,menu,queue]=await Promise.all([shell("index"),api("menu"),api("waitlist")]);
  byId("stat-waitlist").textContent=queue.waiting?queue.waiting+" parties waiting":"No wait at the moment";
  let category=0;const search=byId("menu-search");
  function render(){
    const grid=byId("menu-preview-grid"); grid.replaceChildren();
    for(const m of menu.items.filter(m=>(!category||m.category_id===category)&&m.item_name.toLowerCase().includes(search.value.toLowerCase()))){
      const card=element("article",undefined,"dish-card"), pic=element("div",undefined,"dish-img-wrap"), img=element("img");
      if(m.has_image){img.src="dish-image.php?id="+m.menu_item_id;img.alt=m.item_name;img.loading="lazy";pic.append(img);}
      const body=element("div",undefined,"dish-body"),foot=element("div",undefined,"dish-footer");
      foot.append(element("span",money(m.current_price),"dish-price"),m.availability==="Available"?link("Order now","qr-order.html?dish="+m.menu_item_id,"btn btn-sm btn-secondary"):element("span",m.availability));
      body.append(element("div",menu.categories.find(c=>c.category_id===m.category_id)?.category_name,"dish-cat"),element("strong",m.item_name,"dish-name"),foot);card.append(pic,body);grid.append(card);
    }
    if(!grid.children.length)grid.textContent="No matching dishes.";
  }
  for(const c of [{category_id:0,category_name:"All items"},...menu.categories]){
    const tab=button(c.category_name,()=>{category=c.category_id;for(const t of byId("cat-tabs").children)t.classList.toggle("active",t===tab);render();},"tab-btn"+(c.category_id===0?" active":""));byId("cat-tabs").append(tab);
  }
  search.oninput=render;render();
}
start().catch(failPage);
