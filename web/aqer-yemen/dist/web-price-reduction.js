(() => {
  'use strict';

  const p = window.AqerPlatform;
  const { basis, decimal } = window.AqerListingSai;
  const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;
  const errors = {
    PRICE_REDUCTION_FORBIDDEN: 'صلاحية حسابك لا تتيح تخفيض سعر هذا الإعلان.',
    LISTING_NOT_REDUCIBLE: 'تغيّرت حالة الإعلان. حدّث صفحته للتحقق من إتاحة التخفيض.',
    PRICE_PREVIEW_STALE: 'تغيّر السعر أو السعي. حدّث الإعلان لمعاينة القيم الحالية.',
    SAI_TERMS_MISSING: 'راجع شروط السعي في إدارة الإعلان قبل طلب التخفيض.',
    SAI_TERMS_INVALID: 'راجع شروط السعي في إدارة الإعلان قبل طلب التخفيض.',
    PRICE_PREVIEW_EXPIRED: 'انتهت صلاحية المعاينة. اطلب معاينة جديدة قبل التأكيد.',
    PRICE_PREVIEW_INVALID: 'تعذّر التحقق من المعاينة. اطلب معاينة جديدة.',
  };
  const reductionMessage = error => errors[error.code] || p.errorMessage(error);
  const uncertain = error => !error.status || error.status === 408 || error.status >= 500;

  function validatePreview(quote, key, current, proposal) {
    const original = decimal(quote?.current_price), updated = decimal(quote?.new_price);
    const fees = [quote?.before?.total_sai, quote?.after?.total_sai, quote?.before?.platform_share, quote?.after?.platform_share].map(decimal);
    if (p.id(quote?.property_id) !== key || !original || updated?.cents !== proposal.cents
      || typeof quote.preview_id !== 'string' || !quote.preview_id.trim()
      || typeof quote.operation_id !== 'string' || !uuid.test(quote.operation_id)
      || typeof quote.expires_at !== 'string' || !Number.isFinite(Date.parse(quote.expires_at))
      || !/^[1-9]\d*$/.test(String(quote.sai_term_id ?? '')) || fees.some(fee => !fee)) {
      throw p.valueError('تعذّر تأكيد معاينة السعر والسعي. حدّث الإعلان وحاول مجددًا.');
    }
    if (original.cents !== current.cents || quote.currency !== current.currency || quote.purpose !== current.purpose) {
      throw p.valueError(errors.PRICE_PREVIEW_STALE);
    }
    return { previewId:quote.preview_id, operationId:quote.operation_id, price:updated, fees };
  }

  async function open(ctx, key, allowed, onSaved) {
    const path = '/properties/' + key;
    const endpoint = path + '/price-reduction';
    const read = async signal => {
      const data = await ctx.api(path, { signal });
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
    let quote, inputVersion = 0, previewing = false, saving = false, blocked = false, verifying = false;
    function clearQuote() {
      quote = null;
      verifying = false;
      preview.replaceChildren();
      preview.hidden = confirm.hidden = true;
      submit.hidden = false;
      confirm.textContent = 'أكّد تخفيض السعر';
    }

    async function confirmOperation(confirmed) {
      const response = await ctx.raw(endpoint, {
        method:'PATCH', body:{preview_id:confirmed.previewId}, signal:transfer.signal,
      });
      const receipt = response?.data;
      if (receipt?.saved !== true || receipt.operation_id !== confirmed.operationId || typeof receipt.replayed !== 'boolean'
        || decimal(receipt.applied_price)?.cents !== confirmed.price.cents) {
        throw new Error('Missing price reduction receipt for the quoted operation');
      }
      return receipt;
    }

    async function confirmWithReplay(confirmed) {
      try { return await confirmOperation(confirmed); }
      catch (error) {
        if (!active() || verifying || !uncertain(error)) throw error;
        verifying = true;
        message('جارٍ التحقق من عملية التخفيض نفسها…');
        return confirmOperation(confirmed);
      }
    }

    input.addEventListener('input', () => {
      if (saving || verifying) return;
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
        const result = await ctx.raw(endpoint + '/quote', {
          method:'POST', body:{new_price:proposal.text}, signal:transfer.signal,
        });
        if (!active() || inputVersion !== version) return;
        quote = validatePreview(result?.data, key, current, proposal);
        const [saiBefore, saiAfter, duesBefore, duesAfter] = quote.fees;
        preview.innerHTML = `<div class="price-reduction-table"><table>
          <caption>السعر والسعي ومستحقات المنصة</caption>
          <thead><tr><th scope="col">البند</th><th scope="col">قبل</th><th scope="col">بعد</th></tr></thead>
          <tbody>${[['السعر', current.text, quote.price.text], ['السعي', saiBefore.text, saiAfter.text],
            ['مستحقات المنصة', duesBefore.text, duesAfter.text]].map(([label, before, after]) =>
            `<tr><th scope="row">${label}</th><td>${amount(before)}</td><td>${amount(after)}</td></tr>`).join('')}</tbody>
          </table></div>`;
        message('راجع المعاينة ثم أكّد التخفيض.');
        preview.hidden = confirm.hidden = false;
        submit.hidden = true;
        confirm.focus();
      } catch (error) {
        if (active() && inputVersion === version) {
          if (error.invalidFields?.includes('new_price')) input.setAttribute('aria-invalid', 'true');
          message(reductionMessage(error));
        }
      } finally {
        previewing = submit.disabled = false;
      }
    });

    confirm.addEventListener('click', async () => {
      if (!active() || !quote || saving) return;
      saving = input.disabled = confirm.disabled = close.disabled = true;
      message(verifying ? 'جارٍ التحقق من عملية التخفيض نفسها…' : 'جارٍ حفظ التخفيض…');
      try {
        let receipt;
        try { receipt = await confirmWithReplay(quote); }
        catch (error) {
          if (!active()) return;
          if (uncertain(error) || (verifying && error.status === 429)) {
            verifying = true;
            confirm.textContent = 'تحقّق من التخفيض';
            message(error.status === 429 ? reductionMessage(error)
              : 'تعذّر تأكيد حفظ التخفيض. تحقّق من العملية نفسها عند عودة الاتصال.');
          } else {
            clearQuote();
            blocked = error.code !== 'PRICE_PREVIEW_EXPIRED' && error.status !== 422;
            message(reductionMessage(error));
          }
          return;
        }
        if (!active()) return;
        const currentListing = item => p.id(item?.id) === key && item.is_owner === true && Boolean(basis(item));
        const property = currentListing(receipt.property) ? receipt.property : await read(transfer.signal).catch(() => null);
        if (!active()) return;
        onSaved(currentListing(property) ? property : null);
        dialog.close();
      } finally {
        saving = confirm.disabled = close.disabled = false;
        input.disabled = blocked || verifying;
        submit.disabled = blocked;
        if (active()) (verifying ? confirm : blocked ? close : input).focus();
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
