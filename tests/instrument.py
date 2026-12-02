"""Apply observation to the disposable product copy. Run only after copying the product into the fixture."""
from pathlib import Path

root = Path(__file__).parent / ".runtime/site/usr/plugins/NekoMailVerify/src"
storage = root / "Storage.php"
code = storage.read_text()
assert "fixture_nmv_queries" not in code
code = code.replace("        $statement = $this->pdo->prepare($query);",
                    """        $start = hrtime(true);
        $kind = str_starts_with(ltrim($query), 'SELECT') ? 'read' : 'write';
        $GLOBALS['fixture_nmv_queries'][$kind] = ($GLOBALS['fixture_nmv_queries'][$kind] ?? 0) + 1;
        $statement = $this->pdo->prepare($query);""")
code = code.replace("        return $statement;",
                    """        $GLOBALS['fixture_nmv_sql_ns'] = ($GLOBALS['fixture_nmv_sql_ns'] ?? 0) + hrtime(true) - $start;
        return $statement;""")
storage.write_text(code)
policy = root / "EmailPolicy.php"
code = policy.read_text()
assert "fixture_nmv_policy" not in code
code = code.replace("        return $index ??= self::parseIndex(self::snapshot()['contents']);",
                    """        if ($index === null) {
            $before = memory_get_usage();
            $index = self::parseIndex(self::snapshot()['contents']);
            $GLOBALS['fixture_nmv_policy'] = memory_get_usage() - $before;
        }
        return $index;""")
policy.write_text(code)
