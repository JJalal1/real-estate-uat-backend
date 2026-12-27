(() => {
  'use strict';

  const p = window.AqerPlatform;
  const { basis, decimal } = window.AqerListingSai;
  const uncertain = 'تعذّر تأكيد حفظ التخفيض. أغلق النافذة وحدّث الإعلان للتحقق من السعر قبل محاولة أخرى.';

  function validatePreview(quote, key, current, proposal) {
    const fees = [quote?.saiBefore, quote?.saiAfter, quote?.duesBefore, quote?.duesAfter].map(decimal);
    if (p.id(quote?.id) !== key || quote.currency !== current.currency || quote.purpose !== current.purpose
      || decimal(quote.currentPrice)?.cents !== current.cents || decimal(quote.newPrice)?.cents !== proposal.cents
      || typeof quote.token !== 'string' || !quote.token || fees.some(fee => !fee)) {
      throw p.valueError('تعذّر تأكيد معاينة السعر والسعي. حدّث الإعلان وحاول مجددًا.');
    }
    return fees;
  }

  async function open(ctx, key, adapter, allowed, onSaved) {
    const read = async signal => {
      const data = await ctx.api('/properties/' + key, { signal });
      return data?.property ?? data;
    };
    const listing = await read();
    if (!ctx.active()) return;
    const current = basis(listing);
    if (p.id(listing?.id) !== key || !current || !allowed(listing)) {
      throw p.valueError('تغيّرت بيانات الإعلان أو صلاحياته. حدّث الصفحة وراجع حالته.');
    }
    const amount = value => window.AqerLive.formatPrice(value, current.currency);
    const dialog = document.createElement('dialog');
    dialog.className = 'price-reduction-dialog';
    dialog.setAttribute('aria-labelledby', 'price-reduction-title');
    dialog.innerHTML = `<h2 id="price-reduction-title">تخفيض السعر</h2>
      <p class="web-meta">${p.esc(listing.title || 'إعلان عقاري')}</p>
      <form class="form-stack" novalidate>
        <p class="price-reduction-current">${current.purpose === 'rent' ? 'الإيجار الشهري الحالي' : 'السعر الحالي'} <strong>${amount(current.text)}</strong></p>
        <label>السعر الجديد <input name="price" inputmode="decimal" dir="auto" maxlength="24" autocomplete="off"
          aria-describedby="price-reduction-help price-reduction-status" autofocus></label>
        <p class="web-meta" id="price-reduction-help">أدخل مبلغًا موجبًا أقل من السعر الحالي بعملة الإعلان.</p>
        <div data-reduction-preview hidden></div>
        <p role="status" id="price-reduction-status" class="web-status"></p>
        <div class="web-actions">
          <button class="primary" type="submit">معاينة التخفيض</button>
          <button class="primary" type="button" data-reduction-confirm hidden>أكّد تخفيض السعر</button>
          <button class="secondary" type="button" data-reduction-close>إلغاء</button>
        </div>
      </form>`;
    const form = dialog.querySelector('form');
    const input = form.elements.price;
    const preview = dialog.querySelector('[data-reduction-preview]');
    const status = dialog.querySelector('[role=status]');
    const submit = form.querySelector('[type=submit]');
    const confirm = dialog.querySelector('[data-reduction-confirm]');
    const close = dialog.querySelector('[data-reduction-close]');
    const transfer = new AbortController();
    const active = () => !transfer.signal.aborted && dialog.isConnected && dialog.open && ctx.active();
    const message = text => { status.textContent = text; };
    let quote, inputVersion = 0, previewing = false, saving = false, blocked = false;
    function clearQuote() {
      quote = null;
      preview.replaceChildren();
      preview.hidden = confirm.hidden = true;
      submit.hidden = false;
    }

    input.addEventListener('input', () => {
      inputVersion++;
      input.removeAttribute('aria-invalid');
      clearQuote();
      message('');
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (!active() || previewing || saving || blocked || quote) return;
      const proposal = decimal(input.value);
      if (!proposal || proposal.cents <= 0n || proposal.cents >= current.cents) {
        input.setAttribute('aria-invalid', 'true');
        message('أدخل مبلغًا صالحًا أكبر من صفر وأقل من السعر الحالي.');
        input.focus();
        return;
      }
      previewing = submit.disabled = true;
      message('جارٍ تحميل معاينة السعر والسعي…');
      const version = inputVersion;
      try {
        const result = await adapter.preview(ctx, key, proposal.text, transfer.signal);
        if (!active() || inputVersion !== version) return;
        const [saiBefore, saiAfter, duesBefore, duesAfter] = validatePreview(result, key, current, proposal);
        quote = { token:result.token, price:result.newPrice };
        preview.innerHTML = `<div class="price-reduction-table"><table>
          <caption>السعر والسعي ومستحقات المنصة</caption>
          <thead><tr><th scope="col">البند</th><th scope="col">قبل</th><th scope="col">بعد</th></tr></thead>
          <tbody>${[['السعر', current.text, quote.price], ['السعي', saiBefore.text, saiAfter.text],
            ['مستحقات المنصة', duesBefore.text, duesAfter.text]].map(([label, before, after]) =>
            `<tr><th scope="row">${label}</th><td>${amount(before)}</td><td>${amount(after)}</td></tr>`).join('')}</tbody>
          </table></div>`;
        message('راجع المعاينة ثم أكّد التخفيض.');
        preview.hidden = confirm.hidden = false;
        submit.hidden = true;
        confirm.focus();
      } catch (error) {
        if (active() && inputVersion === version) message(p.errorMessage(error));
      } finally {
        previewing = submit.disabled = false;
      }
    });

    confirm.addEventListener('click', async () => {
      if (!active() || !quote || saving) return;
      const confirmed = quote;
      saving = input.disabled = confirm.disabled = close.disabled = true;
      message('جارٍ حفظ التخفيض…');
      try {
        const receipt = await adapter.commit(ctx, key, confirmed.token, transfer.signal);
        if (!active()) return;
        if (receipt?.saved !== true) throw p.valueError(uncertain);
        const matches = item => {
          const updated = basis(item);
          return p.id(item?.id) === key && item.is_owner === true && item.status === 'published'
            && updated?.purpose === current.purpose && updated.currency === current.currency
            && updated.cents === decimal(confirmed.price)?.cents;
        };
        const property = matches(receipt.property) ? receipt.property : await read(transfer.signal);
        if (!active()) return;
        if (!matches(property)) throw p.valueError(uncertain);
        onSaved(property);
        dialog.close();
      } catch (error) {
        if (!active()) return;
        clearQuote();
        blocked = error.status !== 422;
        const rejected = [403, 409, 410, 412, 422].includes(error.status);
        message(rejected ? p.errorMessage(error) : uncertain);
      } finally {
        saving = confirm.disabled = close.disabled = false;
        input.disabled = submit.disabled = blocked;
        if (active() && !quote) (blocked ? close : input).focus();
      }
    });

    close.onclick = () => dialog.close();
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    return new Promise(resolve => {
      const observer = new MutationObserver(() => { if (!ctx.active() || !dialog.isConnected) finish(); });
      const unsubscribe = window.AqerAuth.onChange(() => finish());
      function finish() {
        transfer.abort();
        observer.disconnect();
        unsubscribe();
        dialog.remove();
        resolve();
      }
      dialog.addEventListener('close', finish, { once:true });
      ctx.root.append(dialog);
      dialog.showModal();
      observer.observe(document.body, { childList:true, subtree:true, attributeFilter:['hidden'] });
    });
  }

  window.AqerPriceReduction = { open };
})();
