package commands

import (
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
)

// inlineCommand matches a command in inline code.
var inlineCommand = regexp.MustCompile("`launchroom ([^`]+)`")

// skillCommands returns the arguments of every `launchroom …` command in a
// Markdown file, in code blocks and in inline code.
func skillCommands(markdown string) [][]string {
	var commands [][]string
	fenced := false
	for _, line := range strings.Split(markdown, "\n") {
		if strings.HasPrefix(line, "```") {
			fenced = !fenced
			continue
		}
		if command, ok := strings.CutPrefix(line, "launchroom "); fenced && ok {
			command, _, _ = strings.Cut(command, " #")
			commands = append(commands, strings.Fields(command))
			continue
		}
		for _, match := range inlineCommand.FindAllStringSubmatch(line, -1) {
			if !strings.HasPrefix(match[1], "<") {
				commands = append(commands, strings.Fields(match[1]))
			}
		}
	}
	return commands
}

// TestSkillCommandsExist keeps skills/launchroom in step with the CLI: agents
// run the commands it names as written.
func TestSkillCommandsExist(t *testing.T) {
	var files []string
	for _, pattern := range []string{"*.md", "references/*.md"} {
		found, err := filepath.Glob(filepath.Join("../../../skills/launchroom", pattern))
		if err != nil {
			t.Fatal(err)
		}
		files = append(files, found...)
	}
	checked := 0
	for _, file := range files {
		data, err := os.ReadFile(file)
		if err != nil {
			t.Fatal(err)
		}
		for _, args := range skillCommands(string(data)) {
			checked++
			checkSkillCommand(t, filepath.Base(file), args)
		}
	}
	if checked < 20 {
		t.Fatalf("found only %d commands in the skill", checked)
	}
}

func checkSkillCommand(t *testing.T, file string, args []string) {
	t.Helper()
	line := "launchroom " + strings.Join(args, " ")
	cmd, rest, err := (&App{}).Root().Find(args)
	if err != nil {
		t.Errorf("%s: %s: %v", file, line, err)
		return
	}
	if !cmd.Runnable() {
		t.Errorf("%s: %s: no such command", file, line)
		return
	}
	if err := cmd.ParseFlags(rest); err != nil {
		t.Errorf("%s: %s: %v", file, line, err)
	}
}
