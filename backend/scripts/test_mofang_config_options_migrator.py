"""Tests for mofang_config_options_migrator (direct config_id and ZJMF 3.7.6 gid links)."""

import unittest

from mofang_config_options_migrator import _build_config_options


class MofangConfigOptionsMigratorTest(unittest.TestCase):
    def test_gid_group_links_support_zjmf_376_schema(self):
        links = [{"id": 133214, "gid": 133214, "pid": 39}]
        options_by_id = {
            1243731: {
                "id": 1243731,
                "gid": 133214,
                "option_name": "os|操作系统",
                "option_type": 5,
                "qty_minimum": 0,
                "qty_maximum": 0,
                "order": 2,
                "hidden": 0,
                "unit": "",
            },
            1243732: {
                "id": 1243732,
                "gid": 133214,
                "option_name": "bw|带宽",
                "option_type": 11,
                "qty_minimum": 20,
                "qty_maximum": 100,
                "order": 1,
                "hidden": 0,
                "unit": "Mbps",
            },
        }
        options_by_gid = {133214: list(options_by_id.values())}
        subs_by_option = {
            1243731: [
                {"id": 6546348, "config_id": 1243731, "option_name": "67|CentOS^CentOS-7.9-x64", "sort_order": 2},
                {"id": 6546349, "config_id": 1243731, "option_name": "68|Ubuntu^Ubuntu-22.04-x64", "sort_order": 1},
            ],
        }

        result = _build_config_options(links, options_by_id, subs_by_option, options_by_gid)
        self.assertIn(39, result)
        items = result[39]
        self.assertEqual([item["field"] for item in items], ["bw", "os"])
        self.assertEqual(items[0]["name"], "带宽")
        self.assertEqual(items[0]["qty_minimum"], 20)
        self.assertEqual(items[0]["qty_maximum"], 100)
        self.assertEqual(items[1]["name"], "操作系统")
        self.assertEqual(
            [sub["version"] for sub in items[1]["sub"]],
            ["Ubuntu^Ubuntu-22.04-x64", "CentOS^CentOS-7.9-x64"],
        )

    def test_direct_config_id_links_remain_supported(self):
        links = [{"pid": 10, "config_id": 500, "qty_minimum": 1, "qty_maximum": 8}]
        options_by_id = {
            500: {"id": 500, "option_name": "CPU", "option_type": 6, "hidden": 0, "unit": "核"},
        }
        result = _build_config_options(links, options_by_id, {}, {})
        self.assertEqual(len(result[10]), 1)
        self.assertEqual(result[10][0]["field"], "cpu")
        self.assertEqual(result[10][0]["qty_minimum"], 1)
        self.assertEqual(result[10][0]["qty_maximum"], 8)

    def test_non_ascii_or_numeric_pipe_prefix_falls_back_to_type_field_map(self):
        links = [{"id": 1, "gid": 900, "pid": 42}]
        options_by_id = {
            101: {"id": 101, "gid": 900, "option_name": "12|操作系统", "option_type": 5, "order": 1, "hidden": 0},
            102: {"id": 102, "gid": 900, "option_name": "内存|Memory", "option_type": 8, "order": 2, "hidden": 0},
        }
        result = _build_config_options(links, options_by_id, {}, {900: list(options_by_id.values())})
        self.assertEqual([item["field"] for item in result[42]], ["os", "memory"])
        self.assertEqual([item["name"] for item in result[42]], ["12|操作系统", "内存|Memory"])


if __name__ == "__main__":
    unittest.main()
