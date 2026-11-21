import subprocess
import sys
import unittest
from pathlib import Path


class FrontendEntryAssetsTest(unittest.TestCase):
    def parse(self, html):
        parser = Path(__file__).with_name('frontend-entry-assets.py')
        return subprocess.run([sys.executable, str(parser)], input=html, text=True, capture_output=True)

    def test_root_and_subpath_entries_map_to_the_nginx_dist_root(self):
        for base in ('', '/console', '/admin', '/portal/console', '/assets'):
            with self.subTest(base=base):
                result = self.parse(f"""<script type="application/json" src="/assets/ignore.js"></script>
                    <script crossorigin src='{base}/assets/js/index-H3_j9.js'
                            type="module"></script>""")
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout, '/assets/js/index-H3_j9.js\n')

    def test_relative_entry_from_the_runtime_configured_html_base(self):
        result = self.parse('<base href="/console/"><script type="module" src="./assets/index.js"></script>')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, '/assets/index.js\n')

    def test_missing_or_external_module_fails(self):
        for src in ('//cdn.example/assets/index.js', 'https://cdn.example/assets/index.js', '/console/../assets/index.js'):
            with self.subTest(src=src):
                result = self.parse(f'<script type="module" src="{src}"></script>')
                self.assertEqual(result.returncode, 1)
                self.assertEqual(result.stdout, '')


if __name__ == '__main__':
    unittest.main()
