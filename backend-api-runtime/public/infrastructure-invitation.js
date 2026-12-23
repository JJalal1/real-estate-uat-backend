(() => {
  'use strict';
  const button=document.getElementById('accept'), status=document.getElementById('status');
  button.addEventListener('click',async()=>{
    button.disabled=true;
    try {
      const id=document.getElementById('invitation-id').value.trim();
      const secret=document.getElementById('invitation-secret').value;
      document.getElementById('invitation-secret').value='';
      await navigator.locks.request('aqer-web-session',{mode:'exclusive'},async()=>{
        const revisionKey='aqer.web.session-revision';
        const revision=Number(localStorage.getItem(revisionKey)??0);
        if (!Number.isSafeInteger(revision) || revision<0 || revision>=Number.MAX_SAFE_INTEGER) throw new Error('تعذر تهيئة جلسة المتصفح.');
        // Use the same lock and revision as ordinary cookie sign-in/logout.
        // These values coordinate tabs only; they carry no credential or claim.
        localStorage.setItem(revisionKey,String(revision));
        const response=await fetch('/api/admin/infrastructure/access/accept',{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({id,secret})});
        if (!response.ok) throw new Error('تعذر قبول الدعوة. تحقق من حساب Google وصلاحية الدعوة.');
        const receipt=(await response.json())?.data;
        if (receipt?.scope!=='infrastructure.read' || !(Date.parse(receipt.expires_at)>Date.now())) throw new Error('تعذر تأكيد جلسة قراءة الإدارة.');
        localStorage.setItem(revisionKey,String(revision+1));
        localStorage.removeItem('aqer.web.logout-pending');
        location.replace('/#admin-infrastructure');
      });
    } catch(error) { status.textContent=error.message; button.disabled=false; }
  });
})();
