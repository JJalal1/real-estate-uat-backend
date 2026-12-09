(() => {
  'use strict';

  // Mirrors PropertySaiService policy v2 and Flutter listingSaiChoices. The API
  // remains authoritative; these choices never calculate a payable settlement.
  const fixedLimit = 99999999999999n;
  const basisLimit = 999999999999900n;
  const digits = value => String(value ?? '').trim()
    .replace(/[٠-٩]/g, c => String(c.charCodeAt(0) - 1632))
    .replace(/[۰-۹]/g, c => String(c.charCodeAt(0) - 1776))
    .replace(/٫/g, '.').replace(/٬/g, ',');

  function decimal(value) {
    const raw = digits(value);
    if (!/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/.test(raw)) return null;
    const [whole, fraction = ''] = raw.replace(/,/g, '').split('.');
    if (whole.length > 14) return null;
    const cents = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
    return { cents, value: Number(cents) / 100, text: money(cents) };
  }

  function money(cents) {
    return `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
  }

  function basis(property) {
    // Existing listings may retain a historical ISO currency. New listing
    // currency choices are constrained separately by the editor schema.
    if (!['sale', 'rent'].includes(property?.purpose) || !/^(?:[A-Z]{3}|YER_NEW)$/.test(property?.currency ?? '')) return null;
    // A rental listing's price can be a historical multi-month advance. Only
    // monthly_rent supplied by the owner API establishes its financial basis.
    const amount = decimal(property.purpose === 'rent' ? property.monthly_rent : property.price);
    if (!amount || amount.cents <= 0n || amount.cents > basisLimit) return null;
    return { ...amount, purpose: property.purpose, currency: property.currency,
      signature: `${property.purpose}|${property.currency}|${amount.text}` };
  }

  function policyValid(policy, purpose) {
    const cap = purpose === 'sale' ? 5 : purpose === 'rent' ? 100 : -1;
    return policy?.sai_policy_version === 2 && policy.purpose === purpose
      && policy.payer === (purpose === 'rent' ? 'tenant' : 'buyer')
      && Array.isArray(policy.amount_types) && ['fixed', 'percentage'].every(mode => policy.amount_types.includes(mode))
      && Number.isFinite(policy.broker_max_rate_percent) && policy.broker_max_rate_percent >= 0
      && Array.isArray(policy.allowed_rate_percents) && policy.allowed_rate_percents.length > 0
      && policy.allowed_rate_percents.every(rate => Number.isInteger(rate) && rate >= 0
        && rate <= Math.min(cap, policy.broker_max_rate_percent));
  }

  function choices(property, policy, mode) {
    const current = basis(property);
    if (!current || !policyValid(policy, property.purpose) || !['fixed', 'percentage'].includes(mode)) return [];
    const result = [];
    for (const rate of policy.allowed_rate_percents) {
      const cents = mode === 'fixed' ? current.cents * BigInt(rate) / 100n : BigInt(rate) * 100n;
      if (cents > fixedLimit || result.some(option => option.cents === cents)) continue;
      result.push({ cents, value: Number(cents) / 100, text: money(cents), rate });
    }
    return result;
  }

  function selection(management) {
    const mode = management?.selection_amount_type ?? management?.sai_amount_type;
    const raw = mode === 'fixed'
      ? management?.fixed_sai_amount ?? (management?.source_mode === 'platform_fallback' ? 0 : null)
      : management?.requested_broker_rate_percent;
    const amount = raw === null || raw === undefined ? null : decimal(raw);
    return ['fixed', 'percentage'].includes(mode) && amount ? { mode, ...amount } : null;
  }

  function confirmed(property, management, policy) {
    const current = basis(property), chosen = selection(management);
    const recorded = decimal(management?.selection_basis_amount);
    const payerAllowed = property?.purpose === 'rent' ? ['tenant', 'landlord'] : ['buyer', 'seller'];
    return Boolean(current && chosen && recorded && management?.configured === true
      && management.sai_policy_version === 2 && management.purpose === current.purpose
      && management.selection_currency === current.currency && recorded.cents === current.cents
      && payerAllowed.includes(management.payer)
      && choices(property, policy, chosen.mode).some(option => option.cents === chosen.cents)
      && (chosen.cents === 0n || (management.sai_amount_type === chosen.mode
        && (chosen.mode !== 'fixed' || management.fixed_sai_currency === current.currency))));
  }

  function sameChoice(property, management, policy, mode, value) {
    const requested = decimal(value), current = selection(management);
    return Boolean(requested && current && confirmed(property, management, policy)
      && current.mode === mode && current.cents === requested.cents);
  }

  function reusable(property, management, policy, mode, value) {
    return sameChoice(property,management,policy,mode,value)
      && (decimal(value).cents === 0n || ['accepted','pending'].includes(management.platform_terms_status));
  }

  function configuration(property, policy, mode, value, accepted) {
    const current = basis(property), chosen = decimal(value);
    if (!current || !policyValid(policy, property.purpose)) throw new Error('تعذّر التحقق من السعر وشروط السعي الحالية. أعد فتح الإعلان بعد تحديث بيانات الخادم.');
    if (!chosen || !choices(property, policy, mode).some(option => option.cents === chosen.cents)) {
      throw new Error('اختر السعي من الخيارات المتاحة للسعر الحالي.');
    }
    if (chosen.cents > 0n && !accepted) throw new Error('أكّد قبول شروط نسبة التطبيق قبل تغيير السعي.');
    return { sai_policy_version: 2, sai_choice_basis: current.signature, sai_payer: policy.payer,
      sai_amount_type: mode, ...(mode === 'fixed' ? { fixed_sai_amount: chosen.value } : { broker_sai_rate_percent: chosen.value }),
      ...(chosen.cents > 0n ? { platform_terms_decision: 'accept' } : {}) };
  }

  function acknowledges(property, policy, response, request) {
    const management = response?.sai_management;
    return sameChoice(property, management, policy, request.sai_amount_type,
      request.sai_amount_type === 'fixed' ? request.fixed_sai_amount : request.broker_sai_rate_percent)
      && management.payer === request.sai_payer
      && (!request.platform_terms_decision || management.platform_terms_status === 'accepted');
  }

  window.AqerListingSai = Object.freeze({ digits, decimal, money, basis, choices, policyValid,
    selection, confirmed, sameChoice, reusable, configuration, acknowledges });
})();
