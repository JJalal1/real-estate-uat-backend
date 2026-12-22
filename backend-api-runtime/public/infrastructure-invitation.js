(() => {
  'use strict';
  const button=document.getElementById('accept'), status=document.getElementById('status');
  button.addEventListener('click',async()=>{
    button.disabled=true;
    try {
      const id=document.getElementById('invitation-id').value.trim();
      const secret=document.getElementById('invitation-secret').value;
      document.getElementById('invitation-secret').value='';
      const response=await fetch('/api/admin/infrastructure/access/accept',{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({id,secret})});
      if (!response.ok) throw new Error('تعذر قبول الدعوة. تحقق من حساب Google وصلاحية الدعوة.');
      location.replace('/#admin-infrastructure');
    } catch(error) { status.textContent=error.message; }
  });
})();
