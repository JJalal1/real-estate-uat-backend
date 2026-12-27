(() => {
  "use strict";

  const artwork = {
    menu: '<path d="M3.5 6.5h17M3.5 12h17M3.5 17.5h17"/>',
    home: '<path d="m2.5 10.5 8.2-7a2 2 0 0 1 2.6 0l8.2 7M5 9v10.5a1 1 0 0 0 1 1h4.2v-6.3h3.6v6.3H18a1 1 0 0 0 1-1V9"/>',
    'user-circle': '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="9" r="2.8"/><path d="M6.4 18a6.2 6.2 0 0 1 11.2 0"/>',
    'user-check': '<circle cx="9" cy="7" r="3"/><path d="M3.5 20v-2a5.5 5.5 0 0 1 9.6-3.7m1-4.2L16.4 12l4-4.2"/>',
    shield: '<path d="M12 2.8 4.5 6v5.5c0 4.4 2.7 7.7 7.5 9.7 4.8-2 7.5-5.3 7.5-9.7V6L12 2.8Z"/><path d="m9 11.8 2 2.1 4-4.2"/>',
    contrast: '<circle cx="12" cy="12" r="8.5"/><path d="M12 3.5a8.5 8.5 0 0 1 0 17Z" fill="currentColor" stroke="none"/>',
    bank: '<path d="m2.5 8.5 9.5-5.5 9.5 5.5V10h-19ZM4 19.5h16M6 10v9.5m6-9.5v9.5m6-9.5v9.5"/><path d="M12 6.6h.01"/>',
    support: '<circle cx="12" cy="12" r="9" fill="currentColor"/><path d="M12 7.7v5m0 3.5h.01" stroke="var(--account-icon-bg)"/>',
    bell: '<path d="M6.5 10a5.5 5.5 0 1 1 11 0v4.6l1.7 2.8H4.8l1.7-2.8V10Zm3.4 10a2.4 2.4 0 0 0 4.2 0"/>',
    search: '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.4 15.4 4.9 4.9"/>',
    mail: '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="m4 7 8 6 8-6"/>',
    phone: '<path d="m7.4 3.8 2.5 4.4-2 2.2a15 15 0 0 0 5.7 5.7l2.2-2 4.4 2.5c.6.4.8 1.1.5 1.7l-.7 1.6c-.3.7-1 1.1-1.8 1C10 20.2 3.8 14 3.1 5.8c-.1-.8.3-1.5 1-1.8l1.6-.7c.6-.3 1.3-.1 1.7.5Z"/>',
    pin: '<path d="M19.5 10c0 5.1-6.1 10.4-7.5 11.5C10.6 20.4 4.5 15.1 4.5 10a7.5 7.5 0 0 1 15 0Z"/><circle cx="12" cy="10" r="2.6"/>',
    plus: '<path d="M12 4.5v15M4.5 12h15"/>',
    "chevron-down": '<path d="m6 9 6 6 6-6"/>',
    "chevron-left": '<path d="m15 6-6 6 6 6"/>',
    "chevron-right": '<path d="m9 6 6 6-6 6"/>',
    "chevron-up": '<path d="m6 15 6-6 6 6"/>',
    "arrow-left": '<path d="M20 12H4m7-7-7 7 7 7"/>',
    "arrow-up-right": '<path d="M5 19 19 5M7 5h12v12"/>',
    heart: '<path d="M20.6 5.5a5.4 5.4 0 0 0-7.6 0l-1 1-1-1a5.4 5.4 0 0 0-7.6 7.6l8.6 8 8.6-8a5.4 5.4 0 0 0 0-7.6Z"/>',
    grid: '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
    filter: '<path d="M3.5 4.5h17l-6.6 7.9v6.1l-3.8 1.8v-7.9Z"/>',
    sort: '<path d="M7 4v16m-3.3-3.4L7 20l3.3-3.4M12.5 5h8M12.5 10h6M12.5 15h3.6"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r=".75"/><circle cx="4.5" cy="12" r=".75"/><circle cx="4.5" cy="18" r=".75"/>',
    more: '<circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>',
    'price-down': '<path d="m3 6 6 6 4-4 8 9m-6 0h6v-6"/>',
    close: '<path d="m6 6 12 12M18 6 6 18"/>',
    check: '<path d="m4.5 12.5 4.8 4.8L20 6.7"/>',
    "check-circle": '<circle cx="12" cy="12" r="9"/><path d="m7.8 12 2.9 3 5.5-6"/>',
    bed: '<path d="M3 18.5V8.8m18 9.7v-5.8a2 2 0 0 0-2-2H9.5M3 15h18M3 18.5V20m18-1.5V20"/><rect x="4.9" y="8.5" width="4.5" height="3.9" rx="1.1"/>',
    bath: '<path d="M2.5 12.5h19m-17.8 0 .9 3.9a3.4 3.4 0 0 0 3.3 2.6h8.2a3.4 3.4 0 0 0 3.3-2.6l.9-3.9M6.5 19l-.7 1.5m11.7-1.5.7 1.5M5.5 12.4V6.3a2.3 2.3 0 0 1 4.6 0v.5m-1.4.2h2.8"/>',
    area: '<rect x="3.5" y="3.5" width="17" height="17" rx="2"/><path d="m7 17 10-10M7 13v4h4m2-10h4v4"/>',
    share: '<circle cx="18" cy="5.5" r="2.7"/><circle cx="6" cy="12" r="2.7"/><circle cx="18" cy="18.5" r="2.7"/><path d="m8.4 10.7 7.2-3.9m-7.2 6.5 7.2 3.9"/>',
    compare: '<path d="M12 3v17M5.5 20.5h13M4.5 7.5l15-3M5.2 7.8l-3 5.9h6l-3-5.9Zm13.6-2.5-3 5.9h6l-3-5.9Z"/>',

    // Property categories share a ground line and a lightly shaded silhouette.
    building: '<path d="M4 20V6l10-3v17m0-12h5.5v12" fill="currentColor" fill-opacity=".07"/><path d="M2.5 20.5h19M7.5 9h3m-3 3.5h3m-3 3.5h3m6.3-4.1h.2m-.2 3.7h.2"/>',
    villa: '<path d="m2.5 11 7.2-6.8L17 11m-12.7-1v10h11V9.5M15.4 12h4.2l2.1 3.2h-6.3" fill="currentColor" fill-opacity=".08"/><path d="M20.4 15.4V20M2 20.5h20M7.6 20v-5.8h3.6V20"/><circle cx="9.7" cy="10.4" r="1.1"/><path d="M17 17.7h1.3"/>',
    apartment: '<path d="M4.7 20.5V4.2A1.2 1.2 0 0 1 5.9 3h10.6a1 1 0 0 1 1 1v16.5" fill="currentColor" fill-opacity=".08"/><path d="M2.7 20.5h18.6M7.7 6.7H10m2.4 0h2.2m-6.9 3.8H10m2.4 0h2.2m-6.9 3.8H10m2.4 0h2.2m-5 6.2v-3h3v3"/>',
    house: '<path d="m2.2 11 9.8-8 9.8 8M5 9.2V20h14V9.2" fill="currentColor" fill-opacity=".08"/><path d="M2.7 20.5h18.6M10 20v-6.2h4V20m1.6-14.4V3.7h2.8V8"/>',
    land: '<path d="m3.8 14.8 10-4.2 6.9 3.6-10 5.1Z" fill="currentColor" fill-opacity=".08"/><path d="M3.8 14.7v-4.2m10 .2V6.9m6.9 7.3v-4.1m-10 9.3v-4.1"/><path d="m6.7 15.7 9.3-4.1" stroke-dasharray="1 2.7"/>',
    shop: '<path d="M4.1 10.8V20h15.8v-9.2M5.4 4h13.2l2.5 5.2H2.9Z" fill="currentColor" fill-opacity=".08"/><path d="M2.9 9.2a2.25 2.25 0 0 0 4.5 0 2.3 2.3 0 0 0 4.6 0 2.3 2.3 0 0 0 4.6 0 2.25 2.25 0 0 0 4.5 0M8 20v-6.8h4V20m3-6.4h2m-14.3 7h18.6"/>',
    office: '<path d="M5 20V4.1h10.3V20m0-10.7h4.1V20" fill="currentColor" fill-opacity=".08"/><path d="M3 20.5h18M8 7.1h4.3M8 10.4h4.3M8 13.7h4.3M9.1 20v-3h2.4v3"/>',
    farm: '<path d="m2.2 12.1 2.1-4.4 4.8-3 5.1 3 1.9 4.4m-12.5-1v8.3H15v-8.3" fill="currentColor" fill-opacity=".08"/><path d="M2.5 20h19M6.7 19.5v-6.4h5.2v6.4m-4.8-5.7 4.5 5.2m.1-5.2-4.6 5.2m.7-9.4h2.8m8.9 9.8v-8m0 5.1-2.3-2m2.3.3 2-2.2"/>',

    layers: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5m-18 4 9 5 9-5"/>',
    inbox: '<path d="m3 13 3-8h12l3 8v5.8a1.2 1.2 0 0 1-1.2 1.2H4.2A1.2 1.2 0 0 1 3 18.8V13Z"/><path d="M3.4 13.2h5l1.6 3h4l1.6-3h5"/>',
    edit: '<path d="m14.8 4.8 4.4 4.4M3.5 20.5l4.7-1 12-12a1.8 1.8 0 0 0 0-2.5l-1.4-1.4a1.8 1.8 0 0 0-2.5 0l-12 12-.8 4.9Z"/>',
    trash: '<path d="M3.5 6.5h17M9 6V4h6v2M6 7.2l.9 12.4a1 1 0 0 0 1 .9h8.2a1 1 0 0 0 1-.9L18 7.2M10 10v7m4-7v7"/>',
    copy: '<rect x="8" y="8.5" width="12.5" height="12.5" rx="2"/><path d="M16.5 8V4.8A1.8 1.8 0 0 0 14.7 3H4.8A1.8 1.8 0 0 0 3 4.8v9.9a1.8 1.8 0 0 0 1.8 1.8H8"/>',
    image: '<rect x="3" y="3.5" width="18" height="17" rx="2"/><circle cx="8.4" cy="8.8" r="1.6"/><path d="m3.5 17 4.4-4.2 3.1 2.9 4.4-5 5.3 6"/>',
    bookmark: '<path d="M6 4.5A1.5 1.5 0 0 1 7.5 3h9A1.5 1.5 0 0 1 18 4.5v16l-6-3.9-6 3.9Z"/>',
    map: '<path d="m2.8 6.1 6.1-2.6 6.2 2.6 6.1-2.6v14.4l-6.1 2.6-6.2-2.6-6.1 2.6Zm6.1-2.6v14.4m6.2-11.8v14.4"/>',
    coins: '<ellipse cx="8.5" cy="7" rx="5.5" ry="2.5"/><path d="M3 7v4c0 1.4 2.5 2.5 5.5 2.5m5.5-6V10M3 11v4c0 1.4 2.5 2.5 5.5 2.5"/><ellipse cx="15.4" cy="12.5" rx="5.6" ry="2.5"/><path d="M9.8 12.5v4.2c0 1.4 2.5 2.5 5.6 2.5s5.6-1.1 5.6-2.5v-4.2"/>',
    key: '<path d="M15.7 3.6a5.1 5.1 0 0 0-6 6.6l-6.5 6.5v3.8H7l1.3-1.3v-2.1h2.2l3.2-3.2a5.1 5.1 0 1 0 2-10.3Z"/><circle cx="16.5" cy="7.5" r="1"/>',
    sliders: '<path d="M3 6h6m4 0h8M3 12h10m4 0h4M3 18h3m4 0h11"/><circle cx="11" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="8" cy="18" r="2"/>',
    tag: '<path d="M3 4.5A1.5 1.5 0 0 1 4.5 3h6.6a2 2 0 0 1 1.4.6l8.3 8.3a1.5 1.5 0 0 1 0 2.1L14 20.8a1.5 1.5 0 0 1-2.1 0l-8.3-8.3a2 2 0 0 1-.6-1.4Z"/><circle cx="7.5" cy="7.5" r="1.25"/>',
    sparkles: '<path d="m10.1 4.6 1.5 5 4.9 1.5-4.9 1.5-1.5 5-1.5-5-4.9-1.5 4.9-1.5ZM18.5 2.6l.9 2.6 2.5.9-2.5.9-.9 2.6-.9-2.6-2.5-.9 2.5-.9Zm0 14.1v3.7m-1.9-1.9h3.8"/>',
    compass: '<circle cx="12" cy="12" r="9"/><path d="m15.9 8.1-2.4 5.4-5.4 2.4 2.4-5.4Z"/>',
    globe: '<circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3.5 9h17m-17 6h17"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2.6"/>',
    mic: '<rect x="9" y="3" width="6" height="12" rx="3"/><path d="M6 11v1a6 6 0 0 0 12 0v-1m-6 7v3"/>',
    restart: '<path d="M8 3v5H3m5 0a8 8 0 1 1-3 8"/>',
    locate: '<circle cx="12" cy="12" r="6.5"/><circle cx="12" cy="12" r="2"/><path d="M12 2.5v3m0 13v3M2.5 12h3m13 0h3"/>',
    draw: '<path d="M3 15c2-8 7-11 9-8 1 2-5 8-3 10s5-1 7-4 4-3 5-1"/>'
  };

  window.aqIcon = function aqIcon(name, size = 20) {
    if (typeof name !== "string" || !Object.prototype.hasOwnProperty.call(artwork, name)) {
      return "";
    }
    const numericSize = typeof size === "number" || typeof size === "string" ? Number(size) : NaN;
    const dimension = Number.isFinite(numericSize) && numericSize > 0 ? numericSize : 20;
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${dimension}" height="${dimension}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${artwork[name]}</svg>`;
  };
})();
