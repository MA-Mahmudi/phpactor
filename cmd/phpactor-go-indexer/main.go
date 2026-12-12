package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type symbol struct {
	Kind string `json:"kind"`
	Name string `json:"name"`
	File string `json:"file"`
	Line int    `json:"line"`
}

var declaration = regexp.MustCompile(`(?m)\b(class|interface|trait|enum|function|const)\s+([A-Za-z_][A-Za-z0-9_]*)`)
var namespaceDeclaration = regexp.MustCompile(`(?m)\bnamespace\s+([A-Za-z_][A-Za-z0-9_\\]*)(?:\s*;|\s*\{)`)

func main() {
	root := flag.String("root", ".", "project root")
	workers := flag.Int("workers", runtime.GOMAXPROCS(0), "number of parsing workers")
	output := flag.String("output", "", "JSON index path; stdout when empty")
	include := flag.String("include", "app,config,routes,packages", "comma-separated project directories")
	exclude := flag.String("exclude", "vendor,storage,bootstrap/cache,tests", "comma-separated paths to exclude")
	flag.Parse()

	if *workers < 1 {
		fail("workers must be at least 1")
	}

	includes := splitPaths(*include)
	excludes := splitPaths(*exclude)
	paths, err := collect(*root, includes, excludes)
	if err != nil {
		fail(err.Error())
	}

	start := time.Now()
	symbols, bytesRead, err := index(paths, *workers)
	if err != nil {
		fail(err.Error())
	}

	result := struct {
		Files   int      `json:"files"`
		Symbols []symbol `json:"symbols"`
		Bytes   int64    `json:"bytes"`
		Seconds float64  `json:"seconds"`
	}{len(paths), symbols, bytesRead, time.Since(start).Seconds()}

	var writer *os.File
	if *output != "" {
		writer, err = os.Create(*output)
		if err != nil {
			fail(err.Error())
		}
		defer writer.Close()
	} else {
		writer = os.Stdout
	}

	encoder := json.NewEncoder(writer)
	encoder.SetEscapeHTML(false)
	if err := encoder.Encode(result); err != nil {
		fail(err.Error())
	}
	fmt.Fprintf(os.Stderr, "indexed %d files and %d symbols in %.2fs (%d bytes)\n", len(paths), len(symbols), result.Seconds, bytesRead)
}

func collect(root string, includes, excludes []string) ([]string, error) {
	seen := make(map[string]struct{})
	paths := make([]string, 0)
	for _, relative := range includes {
		base := filepath.Join(root, relative)
		err := filepath.WalkDir(base, func(path string, entry os.DirEntry, err error) error {
			if err != nil {
				return err
			}
			if entry.IsDir() {
				if path != base && excluded(path, root, excludes) {
					return filepath.SkipDir
				}
				return nil
			}
			if filepath.Ext(path) != ".php" || excluded(path, root, excludes) {
				return nil
			}
			absolute, err := filepath.Abs(path)
			if err != nil {
				return err
			}
			if _, ok := seen[absolute]; !ok {
				seen[absolute] = struct{}{}
				paths = append(paths, absolute)
			}
			return nil
		})
		if err != nil {
			return nil, err
		}
	}

	return paths, nil
}

func index(paths []string, workers int) ([]symbol, int64, error) {
	jobs := make(chan string)
	results := make(chan []symbol)
	errors := make(chan error, 1)
	var bytesRead atomic.Int64
	var group sync.WaitGroup
	for i := 0; i < workers; i++ {
		group.Add(1)
		go func() {
			defer group.Done()
			for path := range jobs {
				content, err := os.ReadFile(path)
				if err != nil {
					errors <- err
					return
				}
				bytesRead.Add(int64(len(content)))
				results <- parse(path, content)
			}
		}()
	}

	go func() {
		for _, path := range paths {
			jobs <- path
		}
		close(jobs)
		group.Wait()
		close(results)
	}()

	all := make([]symbol, 0)
	for records := range results {
		all = append(all, records...)
	}
	select {
	case err := <-errors:
		return nil, bytesRead.Load(), err
	default:
	}
	sort.Slice(all, func(i, j int) bool {
		if all[i].File != all[j].File {
			return all[i].File < all[j].File
		}
		return all[i].Line < all[j].Line
	})
	return all, bytesRead.Load(), nil
}

func parse(path string, content []byte) []symbol {
	clean := maskPHP(content)
	namespaces := namespaceDeclaration.FindAllSubmatchIndex(clean, -1)
	declarations := declaration.FindAllSubmatchIndex(clean, -1)
	result := make([]symbol, 0, len(declarations))
	for _, match := range declarations {
		kind := string(clean[match[2]:match[3]])
		name := string(clean[match[4]:match[5]])
		namespace := ""
		for _, candidate := range namespaces {
			if candidate[0] > match[0] {
				break
			}
			namespace = string(clean[candidate[2]:candidate[3]])
		}
		if namespace != "" {
			name = namespace + "\\" + name
		}
		line := 1 + strings.Count(string(clean[:match[0]]), "\n")
		result = append(result, symbol{kind, name, path, line})
	}
	return result
}

func maskPHP(content []byte) []byte {
	masked := append([]byte(nil), content...)
	for i := 0; i < len(masked); {
		if i+1 < len(masked) && masked[i] == '/' && masked[i+1] == '/' {
			i = maskUntilLine(masked, i)
			continue
		}
		if masked[i] == '#' {
			i = maskUntilLine(masked, i)
			continue
		}
		if i+1 < len(masked) && masked[i] == '/' && masked[i+1] == '*' {
			masked[i], masked[i+1] = ' ', ' '
			i += 2
			for i+1 < len(masked) && !(masked[i] == '*' && masked[i+1] == '/') {
				if masked[i] != '\n' {
					masked[i] = ' '
				}
				i++
			}
			if i+1 < len(masked) {
				masked[i], masked[i+1] = ' ', ' '
				i += 2
			}
			continue
		}
		if masked[i] == '\'' || masked[i] == '"' || masked[i] == '`' {
			i = maskString(masked, i, masked[i])
			continue
		}
		i++
	}
	return masked
}

func maskUntilLine(content []byte, start int) int {
	for start < len(content) && content[start] != '\n' {
		content[start] = ' '
		start++
	}
	return start
}

func maskString(content []byte, start int, quote byte) int {
	content[start] = ' '
	for i := start + 1; i < len(content); i++ {
		if content[i] == '\\' {
			content[i] = ' '
			if i+1 < len(content) && content[i+1] != '\n' {
				content[i+1] = ' '
			}
			i++
			continue
		}
		if content[i] == quote {
			content[i] = ' '
			return i + 1
		}
		if content[i] != '\n' {
			content[i] = ' '
		}
	}
	return len(content)
}

func splitPaths(value string) []string {
	parts := strings.Split(value, ",")
	result := make([]string, 0, len(parts))
	for _, part := range parts {
		part = strings.TrimSpace(part)
		if part != "" {
			result = append(result, filepath.Clean(part))
		}
	}
	return result
}

func excluded(path, root string, excludes []string) bool {
	relative, err := filepath.Rel(root, path)
	if err != nil {
		return false
	}
	for _, excluded := range excludes {
		if relative == excluded || strings.HasPrefix(relative, excluded+string(filepath.Separator)) {
			return true
		}
	}
	return false
}

func fail(message string) {
	fmt.Fprintln(os.Stderr, message)
	os.Exit(1)
}
