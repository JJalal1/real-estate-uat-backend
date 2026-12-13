#!/usr/bin/env python3
"""Derive the Aqari lettering from the Package H vector master."""

import hashlib
import json
from pathlib import Path
import re
import subprocess


ROOT = Path(__file__).resolve().parents[1]
BASE = '9032dd0e60fe697fa253c6414803534eaf6bcea6'
BRAND = Path('mobile_app/assets/brand')
WORDMARK = BRAND / 'aqer-wordmark.svg'
WATERMARK = BRAND / 'aqer-watermark.svg'
ANDROID_VECTOR = Path('mobile_app/android/app/src/main/res/drawable/aqer_wordmark.xml')
GEOMETRY = Path('backend-api-runtime/resources/brand/aqer-approved.json')
BASE_WORDMARK_SHA = '6acb5635709bd1388152e19c2ae3acadfc5ea3ff8562777798ef2d4a82dbccdc'


def baseline(path):
    return subprocess.check_output(['git', 'show', f'{BASE}:{path}'], cwd=ROOT).decode()


def first_path(svg, attribute='d'):
    return re.search(rf'<path {re.escape(attribute)}="([^"]+)"', svg)


def contours(path):
    return [
        [tuple(map(float, point)) for point in re.findall(r'(-?[\d.]+),(-?[\d.]+)', polygon)]
        for polygon in path.split(' Z') if polygon.strip()
    ]


def path_data(polygons):
    return ' '.join('M' + ' L'.join(f'{x:.3f},{y:.3f}' for x, y in polygon) + ' Z' for polygon in polygons)


def transform(points, *, sx=1, sy=1, dx=0, dy=0):
    return [(x * sx + dx, y * sy + dy) for x, y in points]


def cubic_outline(start, segments):
    outline = [start]
    for controls in segments:
        first, second, end = controls
        for step in range(1, 13):
            t = step / 12
            u = 1 - t
            outline.append(tuple(
                u**3 * a + 3 * u**2 * t * b + 3 * u * t**2 * c + t**3 * d
                for a, b, c, d in zip(start, first, second, end)
            ))
        start = end
    return outline


def clip_at_baseline(points, baseline_y):
    clipped = []
    for prior, current in zip(points[-1:] + points[:-1], points):
        old_y, new_y = prior[1], current[1]
        if (old_y <= baseline_y) != (new_y <= baseline_y):
            ratio = (baseline_y - old_y) / (new_y - old_y)
            clipped.append((prior[0] + ratio * (current[0] - prior[0]), baseline_y))
        if new_y <= baseline_y:
            clipped.append(current)
    return clipped


def aqari_contours(old):
    # Reuse the traced REF-B02 lettering, with room before ر for the standalone ي.
    # The original text slot and the adjacent mark keep their original bounds.
    arabic_scale = 1608.145 / 2073.145
    ya = cubic_outline((380, 489), [
        ((355, 458), (296, 433), (245, 452)),
        ((189, 469), (139, 510), (116, 549)),
        ((89, 590), (105, 623), (149, 648)),
        ((185, 668), (242, 677), (270, 698)),
        ((303, 720), (293, 751), (261, 765)),
        ((221, 784), (162, 787), (122, 776)),
        ((87, 767), (66, 737), (74, 689)),
        ((54, 695), (27, 702), (5, 712)),
        ((0, 785), (26, 835), (89, 851)),
        ((161, 873), (267, 861), (322, 831)),
        ((371, 803), (390, 751), (362, 704)),
        ((339, 663), (301, 637), (249, 620)),
        ((217, 610), (175, 606), (190, 578)),
        ((205, 553), (238, 534), (270, 531)),
        ((290, 528), (317, 536), (336, 551)),
        ((353, 535), (368, 510), (380, 489)),
    ])
    left_dot = transform(old[1], sx=.66, sy=.66, dx=45 - 828.509 * .66, dy=885 - 174.545 * .66)
    right_dot = transform(old[2], sx=.66, sy=.66, dx=155 - 956.509 * .66, dy=885 - 174.545 * .66)
    arabic = [transform(points, sx=arabic_scale, dx=465 * arabic_scale) for points in old[:5]]
    arabic += [transform(points, sx=arabic_scale) for points in (ya, left_dot, right_dot)]

    # The lowercase a shares q's bowl and lower baseline, while i uses the
    # same stroke and rounded dot treatment. Retain the traced A, q and r.
    a = clip_at_baseline(old[7], 919.273)
    i = [(1574, 800), (1596.509, 800), (1596.509, 919.273), (1574, 919.273)]
    i_dot = transform(old[1], sx=.22, sy=.22, dx=1573.5 - 828.509 * .22, dy=765 - 174.545 * .22)
    return arabic + [
        transform(old[5], dx=-90),
        transform(old[6], dx=-90),
        transform(old[7], dx=-93),
        transform(old[11], dx=-93),
        transform(a, dx=147),
        transform(old[11], dx=147),
        transform(old[9], dx=-100),
        i,
        i_dot,
    ]


def normalized_layer(polygons):
    layer = {'polygons': [], 'holes': []}
    for points in polygons:
        direction = sum(x * ny - y * nx for (x, y), (nx, ny) in zip(points, points[1:] + points[:1]))
        # The two additions use positive drawing direction for filled contours.
        target = 'polygons' if direction > 0 else 'holes'
        layer[target].append([[round(x / 2760, 7), round((y + 868) / 2760, 7)] for x, y in points])
    return layer


def replace_text_path(source, new_path, attribute='d'):
    old = first_path(source, attribute)
    return source[:old.start(1)] + new_path + source[old.end(1):]


def main():
    original = baseline(WORDMARK)
    assert hashlib.sha256(original.encode()).hexdigest() == BASE_WORDMARK_SHA
    lettering = aqari_contours(contours(first_path(original)[1]))
    # Ensure the newly authored outlines are exterior contours like the original ink.
    for index in (5, 15):
        if not normalized_layer([lettering[index]])['polygons']:
            lettering[index].reverse()
    new_path = path_data(lettering)
    result = replace_text_path(original, new_path)
    (ROOT / WORDMARK).write_text(result)
    (ROOT / 'web/aqer-yemen/dist/assets/aqer-wordmark.svg').write_text(result)
    (ROOT / WATERMARK).write_text(replace_text_path(baseline(WATERMARK), new_path))
    (ROOT / ANDROID_VECTOR).write_text(replace_text_path(baseline(ANDROID_VECTOR), new_path, 'android:pathData'))

    geometry = json.loads(baseline(GEOMETRY))
    geometry['layers'][0] = normalized_layer(lettering)
    (ROOT / GEOMETRY).write_text(json.dumps(geometry, separators=(',', ':')) + '\n')


if __name__ == '__main__':
    main()
