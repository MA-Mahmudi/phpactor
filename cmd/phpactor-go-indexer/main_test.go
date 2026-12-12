package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestParseIgnoresCommentsAndStrings(t *testing.T) {
	content := []byte(`<?php
namespace App\Models;
// class Commented {}
$value = 'function fake() {}';
class Order {}
function buildOrder() {}
`)

	got := parse("Order.php", content)
	if len(got) != 2 {
		t.Fatalf("expected two declarations, got %#v", got)
	}
	if got[0].Name != `App\Models\Order` || got[1].Name != `App\Models\buildOrder` {
		t.Fatalf("unexpected declarations: %#v", got)
	}
}

func TestCollectUsesSelectedDirectoriesAndExcludesNestedPaths(t *testing.T) {
	root := t.TempDir()
	for _, path := range []string{
		"app/Keep.php",
		"app/tests/Skip.php",
		"vendor/Skip.php",
		"config/Keep.php",
		"resources/Skip.php",
	} {
		full := filepath.Join(root, path)
		if err := os.MkdirAll(filepath.Dir(full), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(full, []byte("<?php"), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	paths, err := collect(root, []string{"app", "config"}, []string{"vendor", "app/tests"})
	if err != nil {
		t.Fatal(err)
	}
	if len(paths) != 2 {
		t.Fatalf("expected two files, got %v", paths)
	}
}
