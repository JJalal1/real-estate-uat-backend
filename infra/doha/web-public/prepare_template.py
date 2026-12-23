"""Prepare the public HTML template without the host's locale changing UTF-8."""
from pathlib import Path
import argparse
import re


def render(source: bytes, web_tree: str) -> bytes:
    if not re.fullmatch(r'[0-9a-f]{40}', web_tree):
        raise ValueError('Expected a pinned Git web tree')
    html = source.decode('utf-8')
    if html.count('<head>') != 1 or '/aqari-beta-runtime.js' in html:
        raise ValueError('Unexpected input HTML or runtime already injected')
    html = html.replace('<head>', '<head>\n  <script src="/aqari-beta-runtime.js"></script>')
    html = re.sub(
        r'((?:src|href)=["\x27])([^"\x27]+\.(?:js|css))(["\x27])',
        lambda m: m[0] if '://' in m[2] else m[1] + m[2] + '?aqari_build=' + web_tree + m[3],
        html,
    )
    return html.encode('utf-8')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', type=Path, required=True)
    parser.add_argument('--web-tree', required=True)
    args = parser.parse_args()
    source = args.root / 'web/aqer-yemen/dist/index.html'
    (args.root / 'index.template.html').write_bytes(render(source.read_bytes(), args.web_tree))


if __name__ == '__main__':
    main()
