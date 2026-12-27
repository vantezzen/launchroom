package commands

import (
	"fmt"
	"io"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/output"
)

// How `launchroom import` prints a plan and a run.

// words turns a value into words ("wait_for_data" → "wait for data").
func words(s string) string { return strings.ReplaceAll(s, "_", " ") }

// clock renders an ISO time as the local "15:04" (or as given).
func clock(iso string) string {
	t, err := time.Parse(time.RFC3339, iso)
	if err != nil {
		return iso
	}
	return t.Local().Format("15:04")
}

func count(n int, one, many string) string {
	return fmt.Sprintf("%d %s", n, plural(n, one, many))
}

// planStats is the plan's counts in one line.
func planStats(s api.ImportPlanStats) string {
	parts := []string{count(s.Projects, "project", "projects")}
	for _, c := range []struct {
		n         int
		one, many string
	}{
		{s.Environments, "environment", "environments"},
		{s.Apps, "app", "apps"},
		{s.Databases, "database", "databases"},
		{s.Crons, "cron job", "cron jobs"},
		{s.Volumes, "volume", "volumes"},
		{s.Domains, "domain", "domains"},
	} {
		if c.n > 0 {
			parts = append(parts, count(c.n, c.one, c.many))
		}
	}
	line := strings.Join(parts, ", ")
	if s.ExpectedBytes > 0 {
		line += ", about " + humanBytes(s.ExpectedBytes) + " of data to copy"
	}
	return line
}

// printPlan is the compact review: the counts, each planned project with
// its services and why projects were joined, what can't be imported and
// the warnings.
func (a *App) printPlan(w io.Writer, run api.ProjectImport, plan api.ImportPlan) {
	p := a.Printer
	from := importSource(run)
	_, _ = fmt.Fprintf(w, "\n%s\n", p.Bold("Import from "+from))
	_, _ = fmt.Fprintf(w, "%s\n", planStats(plan.Stats))
	if plan.Stats.Unchanged > 0 {
		_, _ = fmt.Fprintf(w, "%s\n", p.Dim(fmt.Sprintf("%s already imported and unchanged", count(plan.Stats.Unchanged, "service", "services"))))
	}
	for _, pr := range plan.Projects {
		_, _ = fmt.Fprintln(w)
		head := p.Bold(pr.Name)
		if pr.ServerName != nil && *pr.ServerName != "" {
			head += p.Dim("  on " + *pr.ServerName)
		}
		_, _ = fmt.Fprintln(w, head)
		if pr.JoinedBecause != nil && *pr.JoinedBecause != "" {
			_, _ = fmt.Fprintf(w, "  %s\n", p.Dim(*pr.JoinedBecause))
		}
		rows := make([][]string, 0, len(pr.Services))
		for _, svc := range pr.Services {
			kind := svc.Kind
			if svc.Parent != nil && *svc.Parent != "" {
				kind += " of " + *svc.Parent
			}
			rows = append(rows, []string{"  " + svc.Name, p.Dim(kind)})
		}
		p.Table(w, nil, rows)
		for _, n := range pr.Notes {
			_, _ = fmt.Fprintf(w, "  %s\n", p.Dim(n))
		}
		if !pr.Fits {
			_, _ = fmt.Fprintf(w, "  %s\n", p.Warn("⚠ doesn't fit on a server"))
		}
		for _, prob := range pr.Problems {
			_, _ = fmt.Fprintf(w, "  %s %s\n", p.Warn("⚠"), prob)
		}
	}
	var cant, left []string
	for _, it := range plan.Items {
		switch it.Status {
		case api.PlannedServiceStatusCantImport:
			line := it.Name + p.Dim(" ("+it.SourceProject+")")
			if it.Reason != nil && *it.Reason != "" {
				line += ": " + *it.Reason
			}
			cant = append(cant, line)
		case api.PlannedServiceStatusLeftOut:
			left = append(left, it.Name)
		}
	}
	if len(cant) > 0 {
		_, _ = fmt.Fprintf(w, "\n%s\n", p.Bold("Can't be imported"))
		for _, c := range cant {
			_, _ = fmt.Fprintf(w, "  %s %s\n", p.Bad("✕"), c)
		}
	}
	if len(left) > 0 {
		_, _ = fmt.Fprintf(w, "\n%s %s\n", p.Dim("Left out:"), strings.Join(left, ", "))
	}
	if len(plan.Warnings) > 0 {
		_, _ = fmt.Fprintln(w)
		for _, warn := range plan.Warnings {
			_, _ = fmt.Fprintf(w, "%s %s\n", p.Warn("⚠"), warn)
		}
	}
}

// runStatus styles an import's status: an icon and the words.
func (a *App) runStatus(status string) string {
	p := a.Printer
	label := output.StatusLabel(status)
	switch status {
	case api.ProjectImportStatusFinished:
		return p.Good("✓ " + label)
	case api.ProjectImportStatusFinishedWithIssues:
		return p.Warn("⚠ " + label)
	case api.ProjectImportStatusNeedsYou:
		return p.Warn("? " + label)
	case api.ProjectImportStatusCancelled:
		return p.Dim("○ " + label)
	case api.ProjectImportStatusPlanning:
		return "◇ " + label
	default:
		return p.Warn("◌ " + label)
	}
}

// itemStatus styles a row's status, with a copy's progress.
func (a *App) itemStatus(it api.ImportItem) string {
	p := a.Printer
	label := output.StatusLabel(it.Status)
	var s string
	switch it.Status {
	case api.ImportItemStatusDone:
		s = p.Good("✓ " + label)
	case api.ImportItemStatusFailed:
		s = p.Bad("✕ " + label)
	case api.ImportItemStatusRunning:
		s = p.Warn("◌ " + label)
	case api.ImportItemStatusWaiting:
		s = p.Warn("? " + label)
	default:
		s = p.Dim("○ " + label)
	}
	if it.Kind == api.ImportItemKindDatabase && it.CopiedBytes != nil && *it.CopiedBytes > 0 && it.Status != api.ImportItemStatusDone {
		s += " " + humanBytes(*it.CopiedBytes)
		if it.ExpectedBytes != nil && *it.ExpectedBytes > 0 {
			s += " of " + humanBytes(*it.ExpectedBytes)
		}
	}
	return s
}

// itemName is a row's name with its kind ("postgres (database)").
func itemName(it api.ImportItem) string {
	if it.Kind == api.ImportItemKindProject {
		return it.Label
	}
	return it.Label + " (" + it.Kind + ")"
}

// progressSummary is a started import's counters in one line.
func progressSummary(run api.ProjectImport) string {
	pr := run.Progress
	if pr == nil {
		return ""
	}
	line := fmt.Sprintf("%d of %d %s ready", pr.ProjectsReady, pr.ProjectsTotal, plural(pr.ProjectsTotal, "project", "projects"))
	if pr.BytesExpected > 0 {
		line += fmt.Sprintf(", %s of %s copied", humanBytes(pr.BytesCopied), humanBytes(pr.BytesExpected))
	}
	if pr.Issues > 0 {
		line += ", " + count(pr.Issues, "issue", "issues")
	}
	if pr.ResumedAt != nil && *pr.ResumedAt != "" {
		line += ", picked up where it stopped at " + clock(*pr.ResumedAt)
	}
	return line
}

// printRun is an import's rows per project with step and status, the
// rows to retry or skip, and the questions it waits on.
func (a *App) printRun(w io.Writer, run api.ProjectImport) {
	p := a.Printer
	from := importSource(run)
	_, _ = fmt.Fprintf(w, "%s  %s  %s\n", p.Bold("Import from "+from), a.runStatus(run.Status), p.Dim(run.ID))
	switch run.Status {
	case api.ProjectImportStatusDiscovering:
		_, _ = fmt.Fprintln(w, readingLine(run))
	case api.ProjectImportStatusPlanning:
		_, _ = fmt.Fprintf(w, "Not started yet: review and start it with `launchroom import --run %s`.\n", run.ID)
	default:
		if line := progressSummary(run); line != "" {
			_, _ = fmt.Fprintln(w, line)
		}
	}
	if run.Error != nil && *run.Error != "" {
		_, _ = fmt.Fprintf(w, "%s %s\n", p.Bad("✕"), *run.Error)
	}
	_, _ = fmt.Fprintln(w, p.Dim(run.URL))

	var rows [][]string
	var fix []string
	for _, pr := range run.Projects {
		for i, it := range pr.Items() {
			name := pr.Name
			if i > 0 {
				name = "  " + itemName(it)
			}
			note := ""
			if it.Message != nil && *it.Message != "" {
				note = firstLineOf(*it.Message)
			}
			rows = append(rows, []string{name, words(it.Step), a.itemStatus(it), p.Dim(note)})
			if it.CanRetry {
				fix = append(fix, fmt.Sprintf("%s: launchroom import status %s --retry %s", it.Label, run.ID, it.ID))
			}
			if it.CanSkip {
				fix = append(fix, fmt.Sprintf("%s: launchroom import status %s --skip %s", it.Label, run.ID, it.ID))
			}
		}
	}
	if len(rows) > 0 {
		_, _ = fmt.Fprintln(w)
		p.Table(w, []string{"row", "step", "status", ""}, rows)
	}
	if len(fix) > 0 {
		_, _ = fmt.Fprintf(w, "\n%s\n", p.Bold("Retry or skip"))
		for _, f := range fix {
			_, _ = fmt.Fprintf(w, "  %s\n", f)
		}
	}
	if open := openQuestions(run.Questions); len(open) > 0 {
		_, _ = fmt.Fprintln(w)
		a.printQuestions(w, run.ID, open, "Waits on you")
	}
	if d := run.Done; d != nil {
		_, _ = fmt.Fprintf(w, "\n%s\n", p.Bold(d.Title))
		for _, r := range d.Rows {
			line := r.Title
			if r.Detail != nil && *r.Detail != "" {
				line += p.Dim("  " + *r.Detail)
			}
			_, _ = fmt.Fprintf(w, "  %s %s\n", toneMark(p.Good, p.Bad, p.Warn, p.Dim, r.Tone), line)
		}
		if len(d.StaysAtSource) > 0 {
			_, _ = fmt.Fprintf(w, "  %s %s\n", p.Dim("Stays at "+run.SourceLabel+":"), strings.Join(d.StaysAtSource, ", "))
		}
		if d.DomainsToSwitch > 0 {
			_, _ = fmt.Fprintf(w, "  %s still point at %s: switch them on %s/cutover\n", count(d.DomainsToSwitch, "domain", "domains"), run.SourceLabel, strings.TrimRight(run.URL, "/"))
		}
		if d.RevokeHint != "" {
			_, _ = fmt.Fprintf(w, "  %s\n", p.Dim(d.RevokeHint))
		}
	}
}

// toneMark is a StatusTone's mark (never colour alone).
func toneMark(good, bad, warn, dim func(string) string, tone string) string {
	switch tone {
	case "active":
		return good("✓")
	case "failed":
		return bad("✕")
	case "warning":
		return warn("⚠")
	case "progress":
		return warn("◌")
	default:
		return dim("○")
	}
}

func firstLineOf(s string) string {
	line, _, _ := strings.Cut(strings.TrimSpace(s), "\n")
	return line
}

// importSource names the platform and account once: the dashboard's label
// already reads "Netlify (Acme)" when it knows the account.
func importSource(run api.ProjectImport) string {
	from := run.SourceLabel
	if run.Account != nil && *run.Account != "" && !strings.Contains(from, "("+*run.Account+")") && from != *run.Account {
		from += " (" + *run.Account + ")"
	}
	return from
}
