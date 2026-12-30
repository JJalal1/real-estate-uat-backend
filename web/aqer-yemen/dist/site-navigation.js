(() => {
  'use strict';
  const menu=document.querySelector('#site-navigation');
  const links=menu.querySelector('[data-site-links]');
  const entries=[['server-catalog','العقارات','home'],['server-catalog?mode=map','الخريطة','map'],
    ['saved','المفضلة','heart'],['account','حسابي','account'],['support','المساعدة','inbox']];
  let trigger;
  function open(source) {
    trigger=source;
    const admin=window.AqerAdmin;
    const choices=admin.mode()?[...entries,[admin.initial(),admin.entryLabel(),'grid']]:entries;
    links.innerHTML=choices.map(([key,label,icon])=>`<a href="#${key}" ${key.includes('?')?'data-catalog-map':'data-view="'+key+'"'}>${window.aqIcon(icon,21)}<span>${label}</span></a>`).join('');
    source.setAttribute('aria-expanded','true');
    if(!menu.open) menu.showModal();
  }
  function close(){
    if(menu.open)menu.close();
  }
  menu.addEventListener('close',()=>{
    trigger?.setAttribute('aria-expanded','false');
    if(trigger?.isConnected&&!trigger.closest('[hidden]'))trigger.focus({preventScroll:true});
  });
  document.addEventListener('click',event=>{
    const button=event.target.closest('[data-site-menu]');
    if(button){open(button);return;}
    if(event.target.closest('[data-close-site-menu]') || event.target.closest('#site-navigation a')) close();
    if(event.target===menu){
      const box=menu.getBoundingClientRect();
      if(event.clientX<box.left || event.clientX>box.right || event.clientY<box.top || event.clientY>box.bottom)close();
    }
  });
})();
