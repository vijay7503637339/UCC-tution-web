document.addEventListener('DOMContentLoaded',function(){
 const sidebar=document.getElementById('pa-sidebar'),scrim=document.querySelector('.pa-scrim');
 function close(){if(sidebar)sidebar.classList.remove('open');if(scrim)scrim.classList.remove('show');}
 document.querySelectorAll('[data-pa-menu]').forEach(function(btn){btn.addEventListener('click',function(){if(sidebar)sidebar.classList.toggle('open');if(scrim)scrim.classList.toggle('show');});});
 document.querySelectorAll('[data-pa-close]').forEach(function(el){el.addEventListener('click',close);});
 document.querySelectorAll('form[data-confirm]').forEach(function(form){form.addEventListener('submit',function(e){if(!window.confirm(form.dataset.confirm||'Are you sure?'))e.preventDefault();});});
});