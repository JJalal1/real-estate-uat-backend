(() => {
  'use strict';

  // Fictional personas from the Android project's UatWave3MarketplaceSeeder.
  const standardBio = 'أتابع عروض البيع والإيجار في صنعاء، وأرتب المعاينات حسب الوقت المناسب للعميل.';
  const profiles = [
    {
      id: 'broker-strong',
      name: 'أحمد محمد علي الجبري',
      role: 'دلال',
      photo: 'assets/android/broker_senior.jpg',
      bio: 'أساعد الأسر على اختيار العقار المناسب في صنعاء. أركز على وضوح التفاصيل والالتزام بالمواعيد.',
      rating: 4.8, ratings: 5, deals: 6, listings: 4,
      related: ['sanaa-apartment', 'sanaa-house'],
    },
    {
      id: 'broker-medium',
      name: 'ماهر عبدالله محمد الصبري',
      role: 'دلال',
      photo: 'assets/android/broker_mid.jpg',
      bio: standardBio,
      rating: 3.7, ratings: 3, deals: 3, listings: 3,
      related: ['sanaa-villa', 'sanaa-shop'],
    },
    {
      id: 'broker-office',
      name: 'مكتب ركن الدار العقاري',
      role: 'مكتب عقاري',
      photo: 'assets/photos/building.jpg',
      bio: standardBio,
      rating: 4, ratings: 1, deals: 1, listings: 2,
      related: ['sanaa-office', 'sanaa-shop'],
    },
    {
      id: 'broker-new',
      name: 'فارس علي أحمد العنسي',
      role: 'دلال',
      photo: 'assets/android/broker_new.jpg',
      bio: standardBio,
      rating: 4, ratings: 1, deals: 1, listings: 2,
      related: ['sanaa-land'],
    },
  ];

  const countFormat = new Intl.NumberFormat('ar-YE-u-nu-latn', { numberingSystem: 'latn' });
  const scoreFormat = new Intl.NumberFormat('ar-YE-u-nu-latn', {
    numberingSystem: 'latn', minimumFractionDigits: 1, maximumFractionDigits: 1,
  });
  const escape = value => String(value).replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[char]));
  const icon = (name, size) => window.aqIcon(name, size);
  const star = '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 17.27 18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>';
  const verified = '<svg width="14" height="14" viewBox="0 0 24 24" fill="#198ce0" role="img" aria-label="موثّق"><path d="m23 12-2.44-2.78.34-3.68-3.61-.82L15.4 1.5 12 2.96 8.6 1.5 6.71 4.72l-3.61.82.34 3.68L1 12l2.44 2.78-.34 3.68 3.61.82L8.6 22.5 12 21.04l3.4 1.46 1.89-3.22 3.61-.82-.34-3.68L23 12z"/><path fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="m7.8 12.1 2.7 2.8 5.9-6"/></svg>';
  const people = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="7.5" r="3"/><path d="M2.5 19v-2c0-2.4 4-3.5 6.5-3.5s6.5 1.1 6.5 3.5v2Zm13.5-8.7a3 3 0 0 0 0-5.6m2 9c2 .5 3.5 1.5 3.5 3.3v2h-3"/></svg>';

  function ratingsLabel(count) {
    if (!count) return 'بلا تقييمات';
    if (count === 1) return 'تقييم واحد';
    if (count === 2) return 'تقييمان';
    return countFormat.format(count) + (count <= 10 ? ' تقييمات' : ' تقييمًا');
  }

  function metrics(profile) {
    return '<span class="android-broker-metrics">'
      + '<span class="android-broker-stat"><span>' + ratingsLabel(profile.ratings) + '</span><strong>' + star + '<bdi>' + scoreFormat.format(profile.rating) + '</bdi></strong></span>'
      + '<span class="android-broker-stat"><span>صفقات مؤكدة</span><strong>' + countFormat.format(profile.deals) + '</strong></span>'
      + '<span class="android-broker-stat"><span>عقارات نشطة</span><strong>' + countFormat.format(profile.listings) + '</strong></span>'
      + '</span>';
  }

  function media(profile) {
    return '<span class="android-broker-media"><img src="' + escape(profile.photo)
      + '" alt="" width="640" height="640" loading="lazy"><span class="android-broker-role">'
      + people + escape(profile.role) + '</span></span>';
  }

  function card(profile) {
    return '<a class="android-broker-card" href="#broker/' + escape(profile.id) + '" data-open-broker="' + escape(profile.id) + '">'
      + media(profile) + '<span class="android-broker-name"><span>' + escape(profile.name) + '</span>'
      + verified + icon('chevron-left', 18) + '</span>' + metrics(profile) + '</a>';
  }

  function localProfiles(city) {
    return ['صنعاء', 'أمانة العاصمة'].includes(city) ? profiles : [];
  }

  function rail(city) {
    const local = localProfiles(city);
    if (!local.length) return '';
    return '<section class="android-brokers" aria-labelledby="brokers-title">'
      + '<div class="android-rail-heading"><h2 id="brokers-title">أفضل الدلالين في ' + escape(city)
      + '</h2><button type="button" class="android-rail-action" data-rail-action="brokers">رؤية الكل</button></div>'
      + '<div class="android-broker-row" role="group" aria-label="أفضل الدلالين">'
      + local.map(card).join('') + '</div></section>';
  }

  function list(city, role, matchesName) {
    const local = (city ? localProfiles(city) : profiles)
      .filter(profile => (!role || profile.role === role) && matchesName(profile.name));
    if (!local.length) return '<p class="explore-empty">لا توجد ملفات تطابق البحث.</p>';
    return '<div class="android-brokers-preview"><p>ملفات دلالين تجريبية</p><div class="android-broker-directory">'
      + local.map(card).join('') + '</div></div>';
  }

  function detail(id) {
    const profile = profiles.find(entry => entry.id === id);
    if (!profile) return '';
    const related = window.AqerData.filter(item => profile.related.includes(item.id));
    return '<article class="android-broker-detail">' + media(profile)
      + '<h3>' + escape(profile.name) + ' ' + verified + '</h3><p class="android-broker-location">'
      + icon('pin', 15) + ' صنعاء، السبعين</p>' + metrics(profile)
      + '<h4>نبذة عن الدلال</h4><p>' + escape(profile.bio) + '</p>'
      + '<h4>مناطق العمل</h4><p>حدة، بيت بوس، السنينة</p>'
      + '<p class="android-broker-demo">ملف تجريبي من بيانات معاينة عقاري.</p>'
      + '<section class="broker-properties"><h4>عقارات مختارة</h4>' + related.map(window.AqerExplore.listingLink).join('') + '</section></article>';
  }

  window.AqerAndroidBrokers = { rail, list, detail, hasProfile: id => profiles.some(profile => profile.id === id) };
})();
