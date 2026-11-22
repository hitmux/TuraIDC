import re
import sys
from html.parser import HTMLParser


class EntryAssets(HTMLParser):
    def __init__(self):
        super().__init__()
        self.paths = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag != 'script' or attributes.get('type') != 'module':
            return

        # 外层反代移除公开子路径，Nginx 的各端口均从自己的 dist 根目录提供资源。
        match = re.fullmatch(
            r'(?:\./|/(?:[A-Za-z0-9_-]+/)*)(assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9._-]+\.js)',
            attributes.get('src') or '',
        )
        if match:
            self.paths.append('/' + match[1])


if __name__ == '__main__':
    parser = EntryAssets()
    parser.feed(sys.stdin.read())
    parser.close()
    if not parser.paths:
        sys.exit(1)
    print('\n'.join(parser.paths))
