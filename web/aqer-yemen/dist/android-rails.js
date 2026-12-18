(() => {
  'use strict';

  const numbers = new Intl.NumberFormat('ar-YE-u-nu-arab', {maximumFractionDigits: 6});
  const currencyLabels = new Map([
    ['YER', 'ريال'], ['ر.ي', 'ريال'], ['ريال يمني', 'ريال'],
    ['YER_NEW', 'ريال يمني جديد'], ['SAR', 'ريال سعودي'], ['ر.س', 'ريال سعودي'],
    ['USD', 'دولار أمريكي']
  ]);

  function escapeHtml(value) {
    const chars = {'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'};
    return String(value ?? '').replace(/[&<>"']/g, char => chars[char]);
  }

  function icon(name, size) {
    return window.aqIcon(name, size);
  }

  function factsMarkup(item, compact) {
    const facts = [];
    if (item.beds > 0) facts.push(['bed', numbers.format(item.beds) + ' غرف']);
    if (item.baths > 0) facts.push(['bath', numbers.format(item.baths) + ' حمام']);
    if (item.area > 0) {
      const unit = item.areaUnit || 'متر مربع';
      const label = compact && unit === 'متر مربع' ? 'م²' : unit;
      facts.push(['area', numbers.format(item.area) + ' ' + label]);
    }
    if (!facts.length) return '';
    const size = compact ? 12 : 14;
    return '<ul class="android-card-facts">'
      + facts.map(([name, label]) => '<li>' + icon(name, size) + '<span>' + escapeHtml(label) + '</span></li>').join('')
      + '</ul>';
  }

  function locationMarkup(item, compact) {
    const location = item.address || [item.city, item.district].filter(Boolean).join('، ');
    const address = compact
      ? location.split(/[,،]/).map(part => part.trim()).filter(Boolean).slice(0, 2).join('، ')
      : location;
    const detail = compact
      ? (item.locationDetail || item.publicationAge)
      : item.publicationAge;
    if (!address && !detail) return '';
    return '<p class="android-card-location">' + (address ? '<span class="android-card-address">' + escapeHtml(address) + '</span>' : '')
      + (detail ? '<span class="android-card-location-detail">' + (compact && address ? '<span aria-hidden="true"> · </span>' : '') + escapeHtml(detail) + '</span>' : '')
      + '</p>';
  }

  function card(item, options = {}) {
    const {index = 0, saved = false, compared = false, compact = true} = options;
    const {id, title} = item;
    const safeId = escapeHtml(id);
    const safeTitle = escapeHtml(title);
    const rent = item.purpose === 'إيجار' || item.purpose === 'rent';
    const purpose = rent ? 'إيجار' : 'بيع';
    const currency = item.currency || 'YER';
    const currencyLabel = currencyLabels.get(currency.toUpperCase()) || currency;
    const priceLabel = numbers.format(item.price);
    const saveLabel = saved ? 'إزالة من المفضلة' : 'حفظ في المفضلة';
    const compareLabel = compared ? 'مضاف للمقارنة' : 'أضف للمقارنة';
    const photo = item.photo
      ? '<img class="android-card-photo" src="' + escapeHtml(item.photo) + '" alt="" loading="' + (index < 2 ? 'eager' : 'lazy') + '" decoding="async">'
      : '<div class="android-card-missing-photo">' + icon('home', 31) + '</div>';
    const money = '<p class="android-card-price"><bdi>' + priceLabel + '</bdi> <span>' + escapeHtml(currencyLabel) + (rent ? ' شهريًا' : '') + '</span></p>';
    const comparison = '<button type="button" class="android-card-compare" data-compare="' + safeId + '" aria-label="' + compareLabel + '، ' + safeTitle
      + '" aria-pressed="' + compared + '"><span>' + icon(compared ? 'check' : 'plus', compact ? 10 : 13) + compareLabel + '</span></button>';
    const facts = factsMarkup(item, compact);
    return '<article class="android-card' + (compact ? ' android-card-compact' : ' android-card-wide') + '">'
      + '<div class="android-card-media"><a class="android-card-photo-link" href="#property/' + escapeHtml(encodeURIComponent(id)) + '" data-detail="' + safeId + '" aria-label="تفاصيل ' + safeTitle + '">' + photo + '</a>'
      + '<span class="android-card-purpose' + (rent ? ' android-card-rent' : '') + '">' + purpose + '</span>'
      + '<button type="button" class="android-card-save" data-save="' + safeId + '" aria-label="' + saveLabel + '، ' + safeTitle
      + '" aria-pressed="' + saved + '"><span>' + icon('heart', 19) + '</span></button>'
      + (item.isSpotlight ? '<span class="android-card-spotlight">' + icon('sparkles', 13) + 'مميز</span>' : '')
      + '</div><h3 class="android-card-title"><a href="#property/' + escapeHtml(encodeURIComponent(id)) + '" data-detail="' + safeId + '">' + safeTitle + '</a></h3>'
      + locationMarkup(item, compact)
      + '<div class="android-card-price-row">' + money + (compact ? comparison : '') + '</div>'
      + facts + (compact ? '' : comparison) + '</article>';
  }

  function rail(title, items, options = {}) {
    if (!items.length) return '';
    const {savedIds = [], compareIds = [], iconName, actionId, wide = false} = options;
    const saved = new Set(savedIds);
    const compared = new Set(compareIds);
    const action = actionId
      ? '<button type="button" id="' + escapeHtml(actionId) + '" data-rail-action="' + escapeHtml(actionId) + '" class="android-rail-action">رؤية الكل</button>'
      : '';
    const markup = items.map((item, index) => card(item, {
      index,
      saved: saved.has(item.id),
      compared: compared.has(item.id),
      compact: !wide
    }));
    return '<section class="android-property-rail' + (wide ? ' android-rail-wide' : '') + '" aria-label="' + escapeHtml(title) + '">'
      + '<div class="android-rail-heading"><h2>' + (iconName ? icon(iconName, 18) : '') + escapeHtml(title) + '</h2>' + action + '</div>'
      + '<div class="android-rail-row" tabindex="0" role="group" aria-label="' + escapeHtml(title) + '">' + markup.join('') + '</div></section>';
  }

  window.AqerAndroidRails = {card, rail};
})();
