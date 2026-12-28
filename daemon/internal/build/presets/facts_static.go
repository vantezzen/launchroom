package presets

import (
	"io/fs"
	"path"
	"regexp"
	"slices"
	"strings"
)

// StaticFacts are facts about static sites.
type StaticFacts struct {
	// Functions are files another host would run as serverless functions,
	// in the order of functionDirs.
	Functions []string
}

// maxFunctionFiles bounds how many files of a function folder are read.
const maxFunctionFiles = 100

// functionDirs are the folders other hosts run functions from. Files in
// `api` only count when they are written as a handler or in a server
// language: frontends keep their API client in a folder of that name too.
var functionDirs = []struct {
	dir      string
	handlers bool
}{
	{"api", true},
	{"netlify/functions", false},
	{"netlify/edge-functions", false},
	{"supabase/functions", false},
}

var (
	scriptExts   = []string{".js", ".mjs", ".cjs", ".ts", ".mts", ".cts", ".jsx", ".tsx"}
	serverExts   = []string{".py", ".go", ".rb", ".php", ".rs"}
	reTestFile   = regexp.MustCompile(`(?i)(\.(test|spec|stories|d)\.[a-z]+$|_test\.(go|py|rb)$|^test_)`)
	reMethods    = regexp.MustCompile(`(?m)^\s*export\s+(?:async\s+)?(?:function|const|let|var)\s+(?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\b`)
	reHandler    = regexp.MustCompile(`(?m)^\s*(?:export\s+default|module\.exports\s*=|exports\.handler\s*=|export\s+(?:const|async\s+function|function)\s+handler\b)\s*=?\s*(?:async\s*)?(?:function\b\s*\w*\s*)?\(?\s*_?(?:req|request|event)\b`)
	reServerCode = regexp.MustCompile(`@vercel/(?:node|edge|functions)|\b(?:VercelRequest|VercelResponse|NextApiRequest)\b|\bexport\s+const\s+config\s*=\s*\{[^}]*\bruntime\b|\bfrom\s+['"](?:express|hono|fastify|koa)['"]|\brequire\(\s*['"](?:express|fastify|koa)['"]\s*\)`)
	// `function handler(req` … `export default handler`.
	reNamedHandler  = regexp.MustCompile(`(?:function\s+(\w+)\s*|(?:const|let|var)\s+(\w+)\s*(?::[^=\n]+)?=\s*(?:async\s*)?)\(\s*_?(?:req|request|event)\b`)
	reDefaultExport = regexp.MustCompile(`(?m)^\s*(?:export\s+default|module\.exports\s*=)\s+(\w+)\s*;?\s*$`)
)

func gatherFunctions(fsys fs.FS) []string {
	var found []string
	for _, folder := range functionDirs {
		files := 0
		_ = fs.WalkDir(fsys, folder.dir, func(p string, d fs.DirEntry, err error) error {
			if err != nil {
				return nil //nolint:nilerr // best effort: skip unreadable entries
			}
			name := d.Name()
			if d.IsDir() {
				if p != folder.dir && (slices.Contains(skippedDirs, name) || strings.HasPrefix(name, ".") || strings.HasPrefix(name, "_") ||
					strings.Count(p, "/")-strings.Count(folder.dir, "/") > maxScanDepth) {
					return fs.SkipDir
				}
				return nil
			}
			ext := path.Ext(name)
			script, server := slices.Contains(scriptExts, ext), slices.Contains(serverExts, ext)
			if !d.Type().IsRegular() || (!script && !server) || strings.HasPrefix(name, "_") || strings.HasPrefix(name, ".") || reTestFile.MatchString(name) {
				return nil
			}
			if files >= maxFunctionFiles {
				return fs.SkipAll
			}
			files++
			if folder.handlers && script {
				if s, ok := readSmall(fsys, p); !ok || !isHandler(s) {
					return nil
				}
			}
			found = append(found, p)
			return nil
		})
	}
	return found
}

// isHandler reports whether a script answers requests instead of making them.
func isHandler(source string) bool {
	if reMethods.MatchString(source) || reHandler.MatchString(source) || reServerCode.MatchString(source) {
		return true
	}
	m := reDefaultExport.FindStringSubmatch(source)
	if m == nil {
		return false
	}
	for _, h := range reNamedHandler.FindAllStringSubmatch(source, -1) {
		if h[1] == m[1] || (h[2] != "" && h[2] == m[1]) {
			return true
		}
	}
	return false
}
