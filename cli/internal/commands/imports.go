package commands

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/spf13/cobra"
	"golang.org/x/term"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/exitcode"
)

// `launchroom import`: projects from another platform (docs/25-imports.md,
// D134) through the team-wide `projects:import` routes.

const (
	// readingPoll is how often the reading of the source is asked again.
	readingPoll = 2 * time.Second
	// importPoll is how often a started import is asked again (the
	// dashboard moves imports every 15 s).
	importPoll = 5 * time.Second
	// importTokenEnv carries the platform token for scripts.
	importTokenEnv = "LAUNCHROOM_IMPORT_TOKEN" // #nosec G101 -- the variable's name, not a credential
)

const importExitCodes = "Exit codes: 0 imported (or still running with --no-follow/--detach), " +
	"2 the import waits on you (a question, an upload or a failed row) or a usage error, " +
	"6 cancelled or refused, 11 the reading of the platform failed or the import finished with issues."

type importOptions struct {
	source, from, run   string
	baseURL, team       string
	tokenStdin, keep    bool
	allowPrivateNetwork bool
	everything          bool
	projects, leaveOut  []string
	yes, detach         bool
}

func (a *App) importCmd() *cobra.Command {
	var o importOptions
	cmd := &cobra.Command{
		Use:   "import",
		Short: "Import projects from another platform",
		Long: "Moves projects from another platform to launchroom. launchroom reads the platform with a token you create there, " +
			"shows what it will create, asks what only you can decide, then creates the projects, copies the databases and adds the domains.\n\n" +
			"  launchroom import                                  pick the platform and follow the steps\n" +
			"  launchroom import --source railway --token-stdin --everything --yes < token.txt\n" +
			"  launchroom import --from isr_…                     another import from a platform you kept connected\n" +
			"  launchroom import --run irn_…                      continue an import that hasn't started yet\n" +
			"  launchroom import status                           follow the newest open import\n" +
			"  launchroom import answer irn_… QUESTION CHOICE     answer a question it waits on\n\n" +
			"The platform token is read with hidden input on a terminal, else from stdin (--token-stdin) or " + importTokenEnv + "; never as an argument. " +
			"launchroom checks it, keeps it sealed and deletes it when the import ends, unless you pass --keep.\n\n" +
			"Without a terminal, pass --yes to start. Questions that must be answered first are printed with the command that answers each (exit 2). " +
			"Needs a team-wide token with \"Import projects\" (projects:import).\n\n" + importExitCodes,
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error { return a.runImport(cmd.Context(), o) },
	}
	f := cmd.Flags()
	f.StringVar(&o.source, "source", "", "the platform to import from (railway, vercel, coolify, …; see the list on a terminal)")
	f.StringVar(&o.from, "from", "", "start another import from a kept connection (isr_…); no token needed")
	f.StringVar(&o.run, "run", "", "continue an import that is still reading or waiting to start (irn_…)")
	f.StringVar(&o.baseURL, "url", "", "the address of a self-hosted panel (Coolify, Dokploy, …)")
	f.BoolVar(&o.tokenStdin, "token-stdin", false, "read the platform token from stdin")
	f.StringVar(&o.team, "team", "", "only this team or account at the platform, where it has teams (default: all)")
	f.BoolVar(&o.keep, "keep", false, "keep the platform connected after the import, for more imports")
	f.BoolVar(&o.allowPrivateNetwork, "allow-private-network", false, "the panel's address is in a private network")
	f.BoolVar(&o.everything, "everything", false, "import every project (the default)")
	f.StringArrayVar(&o.projects, "project", nil, "import only this project (its ref or name at the platform; repeatable)")
	f.StringArrayVar(&o.leaveOut, "leave-out", nil, "leave out this service (its ref or name at the platform; repeatable)")
	f.BoolVar(&o.yes, "yes", false, "start without asking")
	f.BoolVar(&o.detach, "detach", false, "don't follow the import after it started")
	cmd.MarkFlagsMutuallyExclusive("source", "from", "run")
	cmd.MarkFlagsMutuallyExclusive("everything", "project")
	cmd.MarkFlagsMutuallyExclusive("token-stdin", "from", "run")
	cmd.AddCommand(a.importStatusCmd(), a.importLsCmd(), a.importAnswerCmd(), a.importCancelCmd())
	return cmd
}

// interactive: prompts are allowed (a terminal, not --json).
func (a *App) interactive() bool { return a.Printer.TTY && !a.Printer.JSON }

// reviewOut is where the review goes: stdout for people, stderr with
// --json (stdout then holds only the result).
func (a *App) reviewOut() io.Writer {
	if a.Printer.JSON {
		return a.Printer.Err
	}
	return a.Printer.Out
}

func (a *App) runImport(ctx context.Context, o importOptions) error {
	s, err := a.session()
	if err != nil {
		return err
	}
	var run api.ProjectImport
	switch {
	case o.run != "":
		run, err = s.Client.ProjectImport(ctx, o.run)
	case o.from != "":
		run, err = s.Client.ImportFromSource(ctx, o.from)
	default:
		run, err = a.connectSource(ctx, s, o)
	}
	if err != nil {
		return a.withImportHint(ctx, s, err)
	}
	if run, err = a.followReading(ctx, s, run); err != nil {
		return err
	}
	if run.Status != api.ProjectImportStatusPlanning {
		// Already started (--run): follow it like `import status`.
		return a.followProjectImport(ctx, s, run, !o.detach)
	}
	plan, err := a.chooseImport(ctx, s, run, o)
	if err != nil {
		return a.withImportHint(ctx, s, err)
	}
	w := a.reviewOut()
	a.printPlan(w, run, plan)
	if a.interactive() {
		if plan, err = a.askQuestions(ctx, s, run, plan); err != nil {
			return err
		}
	}
	if open := startQuestions(plan.Questions); len(open) > 0 {
		_, _ = fmt.Fprintln(w)
		a.printQuestions(w, run.ID, open, "Answer before the import can start")
		return exitcode.New(exitcode.Usage, fmt.Errorf("%d %s must be answered before the import can start (see above), then run `launchroom import --run %s`", len(open), plural(len(open), "question", "questions"), run.ID))
	}
	if !plan.CanStart {
		reason := "nothing is left to import with these choices"
		if plan.StartBlocked != nil && *plan.StartBlocked != "" {
			reason = *plan.StartBlocked
		}
		return exitcode.New(exitcode.Refused, errors.New(reason))
	}
	if !o.yes {
		if !a.interactive() {
			return exitcode.Usagef("pass --yes to start the import (there is no terminal to ask on); it continues with `launchroom import --run %s --yes`", run.ID)
		}
		ok, err := a.confirm(fmt.Sprintf("Start the import of %d %s from %s?", plan.Stats.Projects, plural(plan.Stats.Projects, "project", "projects"), run.SourceLabel))
		if err != nil {
			return err
		}
		if !ok {
			return exitcode.Usagef("nothing was started; continue later with `launchroom import --run %s`", run.ID)
		}
	}
	run, err = s.Client.ImportAction(ctx, run.ID, "start")
	if err != nil {
		return a.withImportHint(ctx, s, err)
	}
	if !a.Printer.JSON {
		a.Printer.Info("%s Started the import from %s.", a.Printer.Good("✓"), run.SourceLabel)
		_, _ = fmt.Fprintln(a.Printer.Out)
	}
	return a.followProjectImport(ctx, s, run, !o.detach)
}

// ---- connecting

func (a *App) connectSource(ctx context.Context, s *session, o importOptions) (api.ProjectImport, error) {
	platforms, err := s.Client.ImportPlatforms(ctx)
	if err != nil {
		return api.ProjectImport{}, err
	}
	pl, err := a.pickPlatform(platforms, o.source)
	if err != nil {
		return api.ProjectImport{}, err
	}
	req := api.ConnectImportSourceRequest{Kind: pl.Kind, Keep: o.keep, AllowPrivateNetwork: o.allowPrivateNetwork}
	if pl.NeedsBaseURL {
		u := o.baseURL
		if u == "" {
			if !a.interactive() {
				return api.ProjectImport{}, exitcode.Usagef("pass --url with the address of your %s", pl.Label)
			}
			hint := ""
			if pl.BaseURLPlaceholder != nil {
				hint = " (e.g. " + *pl.BaseURLPlaceholder + ")"
			}
			_, _ = fmt.Fprintf(a.Printer.Err, "Address of your %s%s: ", pl.Label, hint)
			if u, err = a.readLine(); err != nil {
				return api.ProjectImport{}, err
			}
			if u == "" {
				return api.ProjectImport{}, exitcode.Usagef("%s needs its address", pl.Label)
			}
		}
		req.BaseURL = &u
	} else if o.baseURL != "" {
		return api.ProjectImport{}, exitcode.Usagef("%s has no address to set: leave out --url", pl.Label)
	}
	token, err := a.importToken(o, pl)
	if err != nil {
		return api.ProjectImport{}, err
	}
	req.Token = token
	team := o.team
	if team == "" && pl.ScopeLabel != nil && a.interactive() {
		_, _ = fmt.Fprintf(a.Printer.Err, "%s (empty: all): ", *pl.ScopeLabel)
		if team, err = a.readLine(); err != nil {
			return api.ProjectImport{}, err
		}
	}
	if team != "" {
		req.Scope = &team
	}
	if !a.Printer.JSON {
		a.Printer.Info("Checking the token with %s…", pl.Label)
	}
	return s.Client.ConnectImportSource(ctx, req)
}

// pickPlatform is --source's platform (kind or name), else one picked on
// the terminal from the available ones.
func (a *App) pickPlatform(platforms []api.ImportPlatform, source string) (api.ImportPlatform, error) {
	var available []api.ImportPlatform
	kinds := make([]string, 0, len(platforms))
	for _, p := range platforms {
		if p.Available {
			available = append(available, p)
			kinds = append(kinds, p.Kind)
		}
	}
	if source != "" {
		for _, p := range platforms {
			if p.Kind == source || strings.EqualFold(p.Label, source) {
				if !p.Available {
					return api.ImportPlatform{}, exitcode.New(exitcode.Refused, fmt.Errorf("launchroom can't import from %s yet", p.Label))
				}
				return p, nil
			}
		}
		return api.ImportPlatform{}, exitcode.Usagef("--source: no platform %q (one of: %s)", source, strings.Join(kinds, ", "))
	}
	if len(available) == 0 {
		return api.ImportPlatform{}, exitcode.New(exitcode.Refused, errors.New("this launchroom imports from no platform yet"))
	}
	if !a.interactive() {
		return api.ImportPlatform{}, exitcode.Usagef("pass --source (one of: %s)", strings.Join(kinds, ", "))
	}
	labels := make([]string, len(available))
	for i, p := range available {
		labels[i] = p.Label + a.Printer.Dim("  "+p.Summary)
	}
	i, err := a.pick("platform", labels)
	if err != nil {
		return api.ImportPlatform{}, err
	}
	return available[i], nil
}

// importToken reads the platform token: stdin with --token-stdin, the
// environment variable, else hidden input on the terminal. Never argv.
func (a *App) importToken(o importOptions, pl api.ImportPlatform) (string, error) {
	var token string
	switch {
	case o.tokenStdin:
		b, err := io.ReadAll(io.LimitReader(a.input(), 64<<10))
		if err != nil {
			return "", err
		}
		token = string(b)
	case a.Getenv(importTokenEnv) != "":
		token = a.Getenv(importTokenEnv)
	case a.interactive():
		a.printTokenGuide(pl)
		t, err := a.readSecret(pl.TokenLabel + " (hidden): ")
		if err != nil {
			return "", err
		}
		token = t
	default:
		return "", exitcode.Usagef("pass the %s on stdin with --token-stdin or in %s (never as an argument)", pl.TokenLabel, importTokenEnv)
	}
	token = strings.TrimSpace(token)
	if token == "" {
		return "", exitcode.Usagef("the %s is empty", pl.TokenLabel)
	}
	return token, nil
}

// printTokenGuide says where to create the token and what it may do.
func (a *App) printTokenGuide(pl api.ImportPlatform) {
	p := a.Printer
	w := p.Err
	_, _ = fmt.Fprintf(w, "\n%s\n", p.Bold("Import from "+pl.Label))
	if pl.Prerequisite != nil && *pl.Prerequisite != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", *pl.Prerequisite)
	}
	_, _ = fmt.Fprintf(w, "  Create a %s at %s: %s\n", pl.TokenLabel, pl.Label, pl.TokenWhere)
	if len(pl.Scopes) > 0 {
		_, _ = fmt.Fprintf(w, "  It needs: %s\n", strings.Join(pl.Scopes, ", "))
	}
	if pl.TokenCommand != nil && *pl.TokenCommand != "" {
		_, _ = fmt.Fprintf(w, "  Or run: %s\n", *pl.TokenCommand)
	}
	if pl.TokenNote != nil && *pl.TokenNote != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", *pl.TokenNote)
	}
	if pl.ReadOnly != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", p.Dim(pl.ReadOnly))
	}
	if pl.Docs != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", p.Dim("Guide: https://launchroom.vantezzen.io/docs/"+pl.Docs))
	}
	_, _ = fmt.Fprintln(w)
}

// input is stdin through the buffer readLine uses.
func (a *App) input() io.Reader {
	if a.stdin == nil {
		a.stdin = bufio.NewReader(a.Stdin)
	}
	return a.stdin
}

// readSecret reads a line without echo on a terminal (a token, a value).
func (a *App) readSecret(prompt string) (string, error) {
	_, _ = fmt.Fprint(a.Printer.Err, prompt)
	if f, ok := a.Stdin.(*os.File); ok && term.IsTerminal(int(f.Fd())) { // #nosec G115 -- file descriptors fit in int
		b, err := term.ReadPassword(int(f.Fd())) // #nosec G115 -- file descriptors fit in int
		_, _ = fmt.Fprintln(a.Printer.Err)
		return strings.TrimSpace(string(b)), err
	}
	return a.readLine()
}

// ---- reading

// followReading waits while launchroom reads the platform: the phase and
// count as they change, when a paused reading continues. A failed reading
// ends with its sentence and the missing permissions (exit 11).
func (a *App) followReading(ctx context.Context, s *session, run api.ProjectImport) (api.ProjectImport, error) {
	p := a.Printer
	said := ""
	for {
		if d := run.Discovery; d != nil && d.Failure != nil {
			return run, a.readingFailed(run)
		}
		if run.Status != api.ProjectImportStatusDiscovering {
			return run, nil
		}
		if line := readingLine(run); line != said {
			p.Info("%s", line)
			said = line
		}
		if err := s.Client.Sleep(ctx, readingPoll); err != nil {
			return run, err
		}
		next, err := s.Client.ProjectImport(ctx, run.ID)
		if err != nil {
			return run, err
		}
		run = next
	}
}

// readingLine is the reading's progress in words.
func readingLine(run api.ProjectImport) string {
	d := run.Discovery
	line := "Reading " + run.SourceLabel
	if d == nil {
		return line + "…"
	}
	if d.Phase != nil {
		line += ": " + *d.Phase
	}
	if d.Total != nil && *d.Total > 0 {
		line += fmt.Sprintf(" (%d of %d)", d.Done, *d.Total)
	} else if d.Done > 0 {
		line += fmt.Sprintf(" (%d)", d.Done)
	}
	if d.ResumeAt != nil && *d.ResumeAt != "" {
		line += fmt.Sprintf(". %s asked launchroom to slow down; reading continues at %s", run.SourceLabel, clock(*d.ResumeAt))
	}
	return line
}

func (a *App) readingFailed(run api.ProjectImport) error {
	d := run.Discovery
	msg := fmt.Sprintf("reading %s stopped", run.SourceLabel)
	switch {
	case run.Error != nil && *run.Error != "":
		msg += ": " + *run.Error
	case d.Failure != nil:
		msg += ": " + words(*d.Failure)
	}
	for _, m := range d.MissingScopes {
		msg += fmt.Sprintf("\n  The token lacks %s: %s", m.Scope, m.Reason)
	}
	if d.Reconnect {
		msg += "\n  Give it a new token on the import's page: " + run.URL
	} else {
		msg += "\n  Read it again on the import's page: " + run.URL
	}
	return exitcode.New(exitcode.TransferFailed, errors.New(msg))
}

// ---- choosing

// chooseImport saves the choices the flags (or the terminal) make and
// returns the plan for them.
func (a *App) chooseImport(ctx context.Context, s *session, run api.ProjectImport, o importOptions) (api.ImportPlan, error) {
	plan, err := s.Client.ImportPlan(ctx, run.ID)
	if err != nil {
		return plan, err
	}
	choices := api.SaveImportChoicesRequest{Everything: true}
	changed := o.everything
	if len(o.projects) > 0 || (!o.everything && a.interactive()) {
		inv, err := s.Client.ImportInventory(ctx, run.ID)
		if err != nil {
			return plan, err
		}
		var refs []string
		if len(o.projects) > 0 {
			refs, err = matchProjects(inv.Projects, o.projects)
		} else {
			refs, err = a.askProjects(inv.Projects)
		}
		if err != nil {
			return plan, err
		}
		if len(refs) > 0 {
			choices = api.SaveImportChoicesRequest{Projects: refs}
			changed = true
		}
	}
	if len(o.leaveOut) > 0 {
		refs, err := matchServices(plan.Items, o.leaveOut)
		if err != nil {
			return plan, err
		}
		choices.LeaveOut = refs
		changed = true
	}
	if !changed {
		return plan, nil
	}
	return s.Client.SaveImportChoices(ctx, run.ID, choices)
}

func matchProjects(projects []api.ImportInventoryProject, wanted []string) ([]string, error) {
	var refs, names []string
	for _, p := range projects {
		names = append(names, p.Name)
	}
	for _, w := range wanted {
		i := slices.IndexFunc(projects, func(p api.ImportInventoryProject) bool { return p.Ref == w || strings.EqualFold(p.Name, w) })
		if i < 0 {
			return nil, exitcode.New(exitcode.NotFound, fmt.Errorf("--project: no project %q at the platform (projects: %s)", w, strings.Join(names, ", ")))
		}
		refs = append(refs, projects[i].Ref)
	}
	return refs, nil
}

func matchServices(items []api.PlannedService, wanted []string) ([]string, error) {
	var refs []string
	for _, w := range wanted {
		i := slices.IndexFunc(items, func(s api.PlannedService) bool { return s.Ref == w || strings.EqualFold(s.Name, w) })
		if i < 0 {
			return nil, exitcode.New(exitcode.NotFound, fmt.Errorf("--leave-out: no service %q in this import", w))
		}
		refs = append(refs, items[i].Ref)
	}
	return refs, nil
}

// askProjects lets the person pick projects ("1,3"); nil means everything.
func (a *App) askProjects(projects []api.ImportInventoryProject) ([]string, error) {
	if len(projects) < 2 {
		return nil, nil
	}
	w := a.Printer.Err
	_, _ = fmt.Fprintf(w, "\nlaunchroom found %d projects:\n", len(projects))
	for i, p := range projects {
		_, _ = fmt.Fprintf(w, "  %d) %s\n", i+1, p.Name)
	}
	for {
		_, _ = fmt.Fprint(w, "Import everything (Enter), or pick projects (e.g. 1,3): ")
		ans, err := a.readLine()
		if err != nil {
			return nil, err
		}
		if ans == "" {
			return nil, nil
		}
		refs, ok := parsePicks(ans, len(projects))
		if !ok {
			continue
		}
		out := make([]string, len(refs))
		for i, n := range refs {
			out[i] = projects[n].Ref
		}
		return out, nil
	}
}

// parsePicks reads "1,3" or "1 3" into zero-based indexes below n.
func parsePicks(s string, n int) ([]int, bool) {
	var out []int
	for _, f := range strings.FieldsFunc(s, func(r rune) bool { return r == ',' || r == ' ' }) {
		i, err := strconv.Atoi(f)
		if err != nil || i < 1 || i > n {
			return nil, false
		}
		if !slices.Contains(out, i-1) {
			out = append(out, i-1)
		}
	}
	return out, len(out) > 0
}

// ---- questions

// startQuestions are the open questions that hold back the start.
func startQuestions(qs []api.NeedsYouQuestion) []api.NeedsYouQuestion {
	var out []api.NeedsYouQuestion
	for _, q := range qs {
		if q.Open() && q.Wait == api.NeedsYouWaitStart {
			out = append(out, q)
		}
	}
	return out
}

func openQuestions(qs []api.NeedsYouQuestion) []api.NeedsYouQuestion {
	var out []api.NeedsYouQuestion
	for _, q := range qs {
		if q.Open() {
			out = append(out, q)
		}
	}
	return out
}

// askQuestions answers the open questions on the terminal, the ones that
// hold back the start first. Others may wait ("Decide later").
func (a *App) askQuestions(ctx context.Context, s *session, run api.ProjectImport, plan api.ImportPlan) (api.ImportPlan, error) {
	tries := map[string]int{}
	for {
		open := openQuestions(plan.Questions)
		slices.SortStableFunc(open, func(x, y api.NeedsYouQuestion) int {
			return boolRank(x.Wait != api.NeedsYouWaitStart) - boolRank(y.Wait != api.NeedsYouWaitStart)
		})
		i := slices.IndexFunc(open, func(q api.NeedsYouQuestion) bool {
			return tries[q.ID] == 0 || q.Wait == api.NeedsYouWaitStart && tries[q.ID] < 3
		})
		if i < 0 {
			return plan, nil
		}
		q := open[i]
		tries[q.ID]++
		req, ok, err := a.askOne(q, plan, run.SourceLabel)
		if err != nil {
			return plan, err
		}
		if !ok {
			continue
		}
		next, err := s.Client.AnswerImportQuestion(ctx, run.ID, req)
		if err != nil {
			if errors.Is(err, context.Canceled) {
				return plan, err
			}
			a.Printer.Warning("%v", err)
			continue
		}
		plan = next
	}
}

func boolRank(b bool) int {
	if b {
		return 1
	}
	return 0
}

// askOne shows a question and reads its answer; false: decided later.
func (a *App) askOne(q api.NeedsYouQuestion, plan api.ImportPlan, source string) (api.AnswerImportQuestionRequest, bool, error) {
	p := a.Printer
	w := p.Err
	_, _ = fmt.Fprintf(w, "\n%s %s\n", p.Warn("?"), p.Bold(q.Title))
	if q.Detail != nil && *q.Detail != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", p.Dim(*q.Detail))
	}
	if q.Command != nil && *q.Command != "" {
		_, _ = fmt.Fprintf(w, "  %s\n", *q.Command)
	}
	labels := make([]string, 0, len(q.Choices)+1)
	for _, c := range q.Choices {
		labels = append(labels, choiceLabel(q, c, source))
	}
	later := q.Wait != api.NeedsYouWaitStart
	if later {
		labels = append(labels, "Decide later")
	}
	if len(labels) == 0 {
		return api.AnswerImportQuestionRequest{}, false, nil
	}
	i, err := a.pick("answer", labels)
	if err != nil {
		return api.AnswerImportQuestionRequest{}, false, err
	}
	if later && i == len(q.Choices) {
		return api.AnswerImportQuestionRequest{}, false, nil
	}
	req := api.AnswerImportQuestionRequest{QuestionID: q.ID, Choice: q.Choices[i]}
	switch req.Choice {
	case api.NeedsYouChoiceProvideValue:
		name := "the value"
		if q.Variable != nil {
			name = *q.Variable
		}
		v, err := a.readSecret(fmt.Sprintf("Value of %s (hidden): ", name))
		if err != nil || v == "" {
			return req, false, err
		}
		req.Value = &v
	case api.NeedsYouChoiceRename, api.NeedsYouChoiceSetSchedule:
		prompt := "New name: "
		if req.Choice == api.NeedsYouChoiceSetSchedule {
			prompt = "Schedule (cron, e.g. 0 3 * * *): "
		}
		_, _ = fmt.Fprint(w, prompt)
		t, err := a.readLine()
		if err != nil || t == "" {
			return req, false, err
		}
		req.Text = &t
	case api.NeedsYouChoiceUseServer:
		servers := q.Servers
		if len(servers) == 0 {
			servers = plan.Servers
		}
		if len(servers) == 0 {
			p.Warning("there is no server to pick")
			return req, false, nil
		}
		names := make([]string, len(servers))
		for j, srv := range servers {
			names[j] = srv.Name + p.Dim(serverRoom(srv))
		}
		j, err := a.pick("server", names)
		if err != nil {
			return req, false, err
		}
		req.ServerID = &servers[j].ID
	case api.NeedsYouChoicePickRepository:
		if len(plan.Repositories) == 0 {
			p.Warning("no repository to pick: connect the git provider in the dashboard first")
			return req, false, nil
		}
		names := make([]string, len(plan.Repositories))
		for j, r := range plan.Repositories {
			names[j] = r.Name
		}
		j, err := a.pick("repository", names)
		if err != nil {
			return req, false, err
		}
		req.RepositoryID = &plan.Repositories[j].ID
	}
	return req, true, nil
}

func serverRoom(s api.ImportServer) string {
	var parts []string
	if s.FreeMemoryMb != nil {
		parts = append(parts, humanBytes(int64(*s.FreeMemoryMb)*1_000_000)+" memory free")
	}
	if s.FreeDiskMb != nil {
		parts = append(parts, humanBytes(int64(*s.FreeDiskMb)*1_000_000)+" disk free")
	}
	if len(parts) == 0 {
		return ""
	}
	return "  " + strings.Join(parts, ", ")
}

// choiceLabel is a choice in the dashboard's words (needs-you.tsx).
func choiceLabel(q api.NeedsYouQuestion, choice, source string) string {
	switch choice {
	case api.NeedsYouChoiceProvideValue:
		return "Paste the value"
	case api.NeedsYouChoiceLeaveEmpty:
		return "Leave it empty"
	case api.NeedsYouChoiceUseServer:
		return "Pick a server"
	case api.NeedsYouChoiceUseSuggestedName:
		if q.Suggestion != nil {
			return "Use " + *q.Suggestion
		}
		return "Use the suggested name"
	case api.NeedsYouChoiceRename:
		return "Choose another name"
	case api.NeedsYouChoiceLeave:
		return "Leave it there"
	case api.NeedsYouChoiceMoveHere:
		return "Move it here"
	case api.NeedsYouChoiceCheckAgain, api.NeedsYouChoiceCredentialsAdded:
		return "Check again"
	case api.NeedsYouChoiceUpload:
		switch q.Type {
		case api.NeedsYouTypeVolumeData:
			return "Upload files after the import"
		case api.NeedsYouTypePersistentRedis:
			return "Upload an RDB file after the import"
		}
		return "Upload a dump after the import"
	case api.NeedsYouChoiceStartEmpty:
		return "Start empty"
	case api.NeedsYouChoiceKeepAtSource:
		return "Keep it on " + source
	case api.NeedsYouChoiceWithoutExtension:
		return "Import without it"
	case api.NeedsYouChoiceSetSchedule:
		return "Set a schedule"
	case api.NeedsYouChoicePickRepository:
		return "Pick a repository"
	case api.NeedsYouChoiceCopy:
		return "Copy its data"
	default:
		return words(choice)
	}
}

// answerCommand is the command that answers q with its first choice.
func answerCommand(runID string, q api.NeedsYouQuestion) string {
	choice := ""
	if len(q.Choices) > 0 {
		choice = q.Choices[0]
	}
	argv := []string{"launchroom", "import", "answer", runID, q.ID, choice}
	switch choice {
	case api.NeedsYouChoiceProvideValue:
		argv = append(argv, "--value-stdin")
	case api.NeedsYouChoiceRename:
		argv = append(argv, "--text", "NAME")
	case api.NeedsYouChoiceSetSchedule:
		argv = append(argv, "--text", "0 3 * * *")
	case api.NeedsYouChoiceUseServer:
		id := "srv_…"
		if len(q.Servers) > 0 {
			id = q.Servers[0].ID
		}
		argv = append(argv, "--server", id)
	case api.NeedsYouChoicePickRepository:
		// Without --repository the command lists the repositories.
		argv = append(argv, "--repository", "OWNER/NAME")
	}
	return quoteArgv(argv)
}

// printQuestions lists questions with the command that answers each.
func (a *App) printQuestions(w io.Writer, runID string, qs []api.NeedsYouQuestion, heading string) {
	p := a.Printer
	_, _ = fmt.Fprintln(w, p.Bold(heading))
	for _, q := range qs {
		_, _ = fmt.Fprintf(w, "  %s %s\n", p.Warn("?"), q.Title)
		if q.Detail != nil && *q.Detail != "" {
			_, _ = fmt.Fprintf(w, "    %s\n", p.Dim(*q.Detail))
		}
		_, _ = fmt.Fprintf(w, "    %s %s\n", p.Dim("choices:"), strings.Join(q.Choices, ", "))
		_, _ = fmt.Fprintf(w, "    %s\n", answerCommand(runID, q))
		if len(q.Choices) > 0 && q.Choices[0] == api.NeedsYouChoicePickRepository {
			_, _ = fmt.Fprintf(w, "    %s\n", p.Dim("without --repository it lists the repositories you can pick"))
		}
	}
}

// ---- following

// followProjectImport follows a started import until it ends or waits on
// the person (follow false: prints it once), then prints its rows and
// exits with its outcome (importOutcome).
func (a *App) followProjectImport(ctx context.Context, s *session, run api.ProjectImport, follow bool) error {
	p := a.Printer
	said := map[string]string{}
	for follow && !run.Finished && !waitsOnYou(run) {
		if d := run.Discovery; run.Status == api.ProjectImportStatusDiscovering && d != nil && d.Failure != nil {
			break
		}
		if !p.JSON {
			for _, line := range a.progressLines(run, said) {
				p.Info("%s", line)
			}
		}
		if err := s.Client.Sleep(ctx, importPoll); err != nil {
			return err
		}
		next, err := s.Client.ProjectImport(ctx, run.ID)
		if err != nil {
			return err
		}
		run = next
	}
	if err := p.Result(run, func(w io.Writer) { a.printRun(w, run) }); err != nil {
		return err
	}
	return importOutcome(run)
}

// waitsOnYou: the import can't go on without the person (not started
// yet, a question, an upload, a failed row).
func waitsOnYou(run api.ProjectImport) bool {
	return run.Status == api.ProjectImportStatusPlanning || run.Status == api.ProjectImportStatusNeedsYou
}

// progressLines are the rows that changed since the last poll, and the
// counters line when it changed.
func (a *App) progressLines(run api.ProjectImport, said map[string]string) []string {
	var out []string
	if run.Status == api.ProjectImportStatusDiscovering {
		if line := readingLine(run); said["reading"] != line {
			said["reading"] = line
			out = append(out, line)
		}
		return out
	}
	if line := progressSummary(run); line != "" && said["progress"] != line {
		said["progress"] = line
		out = append(out, a.Printer.Dim(line))
	}
	for _, pr := range run.Projects {
		for _, it := range pr.Items() {
			key := it.Step + " " + it.Status + " " + copyTenth(it)
			if said[it.ID] == key {
				continue
			}
			said[it.ID] = key
			out = append(out, fmt.Sprintf("%s › %s  %s  %s", pr.Name, itemName(it), words(it.Step), a.itemStatus(it)))
		}
	}
	return out
}

// copyTenth is a copy's progress in tenths, so a long copy prints a line
// every 10 % and not every poll.
func copyTenth(it api.ImportItem) string {
	if it.CopiedBytes == nil || it.ExpectedBytes == nil || *it.ExpectedBytes <= 0 {
		return ""
	}
	return strconv.FormatInt(*it.CopiedBytes*10 / *it.ExpectedBytes, 10)
}

// importOutcome is the exit code of an import as it stands.
func importOutcome(run api.ProjectImport) error {
	switch {
	case run.Status == api.ProjectImportStatusFinished:
		return nil
	case run.Status == api.ProjectImportStatusFinishedWithIssues:
		issues := 0
		if run.Progress != nil {
			issues = run.Progress.Issues
		}
		msg := "the import finished with issues"
		if issues > 0 {
			msg = fmt.Sprintf("the import finished with %d %s", issues, plural(issues, "issue", "issues"))
		}
		return exitcode.New(exitcode.TransferFailed, fmt.Errorf("%s (retry or skip the rows above, or see %s)", msg, run.URL))
	case run.Status == api.ProjectImportStatusCancelled:
		return exitcode.New(exitcode.Refused, errors.New("the import was cancelled; projects it created stay"))
	case run.Discovery != nil && run.Discovery.Failure != nil && run.Status == api.ProjectImportStatusDiscovering:
		return exitcode.New(exitcode.TransferFailed, fmt.Errorf("reading %s stopped (see %s)", run.SourceLabel, run.URL))
	case run.Status == api.ProjectImportStatusPlanning:
		return exitcode.New(exitcode.Usage, fmt.Errorf("the import hasn't started: review and start it with `launchroom import --run %s`", run.ID))
	case run.Status == api.ProjectImportStatusNeedsYou:
		return exitcode.New(exitcode.Usage, fmt.Errorf("the import waits on you (see above); follow it again with `launchroom import status %s`", run.ID))
	default:
		return nil
	}
}

// ---- status

type importStatusOptions struct {
	noFollow    bool
	retry, skip string
	yes         bool
}

func (a *App) importStatusCmd() *cobra.Command {
	var o importStatusOptions
	cmd := &cobra.Command{
		Use:   "status [RUN]",
		Short: "Follow an import: each project, database, volume and domain",
		Long: "Shows an import's rows (default: the newest open import) and follows it until it ends or waits on you. " +
			"Questions it waits on are printed with the command that answers each.\n\n" +
			"  launchroom import status                       follow the newest open import\n" +
			"  launchroom import status irn_… --no-follow     print it once\n" +
			"  launchroom import status --retry iri_…         retry a failed row from the step that failed\n" +
			"  launchroom import status --skip iri_…          skip a row (a database asks first, or pass --yes)\n\n" +
			"Skipping a database starts its apps on an empty database.\n\n" + importExitCodes,
		Args: cobra.MaximumNArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			return a.importStatus(cmd.Context(), firstArg(args), o)
		},
	}
	f := cmd.Flags()
	f.BoolVar(&o.noFollow, "no-follow", false, "print the import once")
	f.StringVar(&o.retry, "retry", "", "retry this failed row (iri_… or its name)")
	f.StringVar(&o.skip, "skip", "", "skip this row (iri_… or its name)")
	f.BoolVar(&o.yes, "yes", false, "skip a database without asking")
	cmd.MarkFlagsMutuallyExclusive("retry", "skip")
	return cmd
}

func firstArg(args []string) string {
	if len(args) == 0 {
		return ""
	}
	return args[0]
}

func (a *App) importStatus(ctx context.Context, ref string, o importStatusOptions) error {
	s, err := a.session()
	if err != nil {
		return err
	}
	run, err := a.findProjectImport(ctx, s, ref)
	if err != nil {
		return a.withImportHint(ctx, s, err)
	}
	if o.retry != "" || o.skip != "" {
		if run, err = a.importItemAction(ctx, s, run, o); err != nil {
			return a.withImportHint(ctx, s, err)
		}
	}
	return a.followProjectImport(ctx, s, run, !o.noFollow)
}

// findProjectImport is the import ref names, else the newest open one
// (not finished yet), else the newest.
func (a *App) findProjectImport(ctx context.Context, s *session, ref string) (api.ProjectImport, error) {
	if ref != "" {
		return s.Client.ProjectImport(ctx, ref)
	}
	list, err := s.Client.ProjectImports(ctx)
	if err != nil {
		return api.ProjectImport{}, err
	}
	if len(list) == 0 {
		return api.ProjectImport{}, exitcode.New(exitcode.NotFound, errors.New("this team has no imports yet: start one with `launchroom import`"))
	}
	pick := list[0]
	for _, r := range list {
		if !r.Finished {
			pick = r
			break
		}
	}
	return s.Client.ProjectImport(ctx, pick.ID)
}

func (a *App) importItemAction(ctx context.Context, s *session, run api.ProjectImport, o importStatusOptions) (api.ProjectImport, error) {
	ref := o.retry + o.skip
	var it *api.ImportItem
	for _, pr := range run.Projects {
		for _, x := range pr.Items() {
			if x.ID == ref || strings.EqualFold(x.Label, ref) {
				if it != nil && it.ID != x.ID {
					return run, exitcode.Usagef("several rows are called %q: pass the row's id (iri_…)", ref)
				}
				x := x
				it = &x
			}
		}
	}
	if it == nil {
		return run, exitcode.New(exitcode.NotFound, fmt.Errorf("the import has no row %q (see `launchroom import status %s --no-follow`)", ref, run.ID))
	}
	p := a.Printer
	if o.retry != "" {
		next, err := s.Client.RetryImportItem(ctx, run.ID, it.ID)
		if err == nil && !p.JSON {
			p.Info("%s Retrying %s from %s.", p.Good("✓"), it.Label, words(deref(it.FailedStep)))
		}
		return next, err
	}
	confirmed := false
	if it.Kind == api.ImportItemKindDatabase {
		warning := "Its apps start on an empty database."
		if it.SkipWarning != nil && *it.SkipWarning != "" {
			warning = *it.SkipWarning
		}
		if !o.yes {
			if !a.interactive() {
				return run, exitcode.Usagef("skipping the database %s: %s Pass --yes to skip it", it.Label, warning)
			}
			ok, err := a.confirm(fmt.Sprintf("Skip the database %s? %s", it.Label, warning))
			if err != nil {
				return run, err
			}
			if !ok {
				return run, exitcode.Usagef("nothing was skipped")
			}
		}
		confirmed = true
	}
	next, err := s.Client.SkipImportItem(ctx, run.ID, it.ID, confirmed)
	if err == nil && !p.JSON {
		p.Info("%s Skipped %s.", p.Good("✓"), it.Label)
	}
	return next, err
}

// ---- ls, answer, cancel

func (a *App) importLsCmd() *cobra.Command {
	return &cobra.Command{
		Use:     "ls",
		Aliases: []string{"list"},
		Short:   "List the team's imports, newest first",
		Args:    cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			s, err := a.session()
			if err != nil {
				return err
			}
			list, err := s.Client.ProjectImports(cmd.Context())
			if err != nil {
				return a.withImportHint(cmd.Context(), s, err)
			}
			if list == nil {
				list = []api.ProjectImportSummary{}
			}
			return a.Printer.Result(list, func(w io.Writer) {
				if len(list) == 0 {
					_, _ = fmt.Fprintln(w, "No imports yet: start one with `launchroom import`.")
					return
				}
				rows := make([][]string, 0, len(list))
				for _, r := range list {
					rows = append(rows, []string{r.ID, r.SourceLabel, a.runStatus(r.Status), fmt.Sprintf("%d of %d", r.ProjectsReady, r.ProjectsTotal), shortTime(r.CreatedAt)})
				}
				a.Printer.Table(w, []string{"import", "from", "status", "projects ready", "created"}, rows)
			})
		},
	}
}

func (a *App) importAnswerCmd() *cobra.Command {
	var text, server, repository string
	var valueStdin bool
	cmd := &cobra.Command{
		Use:   "answer RUN QUESTION CHOICE",
		Short: "Answer a question an import waits on",
		Long: "Answers one of an import's questions, before or after it started. `launchroom import status` prints each open question with its command.\n\n" +
			"  launchroom import answer irn_… value_unknown:… provide_value --value-stdin < value.txt\n" +
			"  launchroom import answer irn_… choose_server:… use_server --server srv_…\n" +
			"  launchroom import answer irn_… cron_schedule:… set_schedule --text \"0 3 * * *\"\n" +
			"  launchroom import answer irn_… pick_repository:… pick_repository            (lists the repositories)\n" +
			"  launchroom import answer irn_… pick_repository:… pick_repository --repository acme/shop\n" +
			"  launchroom import answer irn_… reach_database:… backup_link --value-stdin < link.txt   (heroku pg:backups:url)\n\n" +
			"A value is read from stdin (or with hidden input on a terminal), sealed by launchroom and never shown again. " +
			"Choices: " + strings.Join(api.NeedsYouChoiceValues, ", ") + ".",
		Args: cobra.ExactArgs(3),
		RunE: func(cmd *cobra.Command, args []string) error {
			ctx := cmd.Context()
			req := api.AnswerImportQuestionRequest{QuestionID: args[1], Choice: args[2]}
			if !slices.Contains(api.NeedsYouChoiceValues, req.Choice) {
				return exitcode.Usagef("%q is not a choice (%s)", req.Choice, strings.Join(api.NeedsYouChoiceValues, ", "))
			}
			if text != "" {
				req.Text = &text
			}
			if server != "" {
				req.ServerID = &server
			}
			// A pasted value and a link to a dump carry access: read like a secret, never argv.
			if req.Choice == api.NeedsYouChoiceProvideValue || req.Choice == api.NeedsYouChoiceBackupLink {
				v, err := a.answerValue(valueStdin)
				if err != nil {
					return err
				}
				req.Value = &v
			} else if valueStdin {
				return exitcode.Usagef("--value-stdin goes with provide_value and backup_link only")
			}
			s, err := a.session()
			if err != nil {
				return err
			}
			if req.Choice == api.NeedsYouChoicePickRepository {
				id, err := a.importRepository(ctx, s, args[0], repository)
				if err != nil {
					return err
				}
				req.RepositoryID = &id
			} else if repository != "" {
				return exitcode.Usagef("--repository goes with pick_repository only")
			}
			plan, err := s.Client.AnswerImportQuestion(ctx, args[0], req)
			if err != nil {
				return a.withImportHint(ctx, s, err)
			}
			return a.Printer.Result(plan, func(w io.Writer) {
				p := a.Printer
				title := req.QuestionID
				if i := slices.IndexFunc(plan.Questions, func(q api.NeedsYouQuestion) bool { return q.ID == req.QuestionID }); i >= 0 {
					title = plan.Questions[i].Title
				}
				_, _ = fmt.Fprintf(w, "%s Answered: %s\n", p.Good("✓"), title)
				if open := openQuestions(plan.Questions); len(open) > 0 {
					_, _ = fmt.Fprintln(w)
					a.printQuestions(w, args[0], open, "Still open")
				} else if plan.Status == api.ProjectImportStatusPlanning {
					_, _ = fmt.Fprintf(w, "Nothing else is open: start it with `launchroom import --run %s`.\n", args[0])
				}
			})
		},
	}
	f := cmd.Flags()
	f.StringVar(&text, "text", "", "rename: the new name; set_schedule: the cron schedule")
	f.BoolVar(&valueStdin, "value-stdin", false, "provide_value, backup_link: read the value or the link from stdin")
	f.StringVar(&server, "server", "", "use_server: the server's id (srv_…)")
	f.StringVar(&repository, "repository", "", "pick_repository: the repository's name (owner/name) or id; without it, the repositories are listed")
	return cmd
}

// importRepository resolves --repository (a repository's id or its
// name) against the repositories the import's team can pick. Without it,
// it lists them and returns a usage error, so a script sees the question
// is still open.
func (a *App) importRepository(ctx context.Context, s *session, runID, want string) (string, error) {
	plan, err := s.Client.ImportPlan(ctx, runID)
	if err != nil {
		return "", a.withImportHint(ctx, s, err)
	}
	repos := plan.Repositories
	if want != "" {
		for _, r := range repos {
			if r.ID == want || strings.EqualFold(r.Name, want) {
				return r.ID, nil
			}
		}
		return "", exitcode.Usagef("%q isn't a repository this import can use: run the command without --repository to list them", want)
	}
	if len(repos) == 0 {
		return "", exitcode.Usagef("no repository to pick: connect the git provider in the dashboard first")
	}
	if err := a.Printer.Result(repos, func(w io.Writer) {
		rows := make([][]string, 0, len(repos))
		for _, r := range repos {
			rows = append(rows, []string{r.Name, r.ID})
		}
		a.Printer.Table(w, []string{"repository", "id"}, rows)
	}); err != nil {
		return "", err
	}
	return "", exitcode.Usagef("pick one with --repository NAME")
}

// answerValue reads a pasted value: stdin with --value-stdin (one trailing
// newline dropped), else hidden input on a terminal. Never argv.
func (a *App) answerValue(fromStdin bool) (string, error) {
	var v string
	switch {
	case fromStdin:
		b, err := io.ReadAll(io.LimitReader(a.input(), 1<<20))
		if err != nil {
			return "", err
		}
		v = strings.TrimSuffix(strings.TrimSuffix(string(b), "\n"), "\r")
	case a.interactive():
		t, err := a.readSecret("Value (hidden): ")
		if err != nil {
			return "", err
		}
		v = t
	default:
		return "", exitcode.Usagef("the value or link is read from stdin: pass --value-stdin")
	}
	if v == "" {
		return "", exitcode.Usagef("the value is empty: answer leave_empty to leave it empty")
	}
	return v, nil
}

func (a *App) importCancelCmd() *cobra.Command {
	var yes bool
	cmd := &cobra.Command{
		Use:   "cancel [RUN]",
		Short: "Cancel an import (default: the newest open one)",
		Long: "Stops an import. Projects it already created stay; a copy already running on a server finishes there unused. " +
			"The platform's token is deleted unless the connection is kept. Asks first on a terminal; pass --yes in scripts.",
		Args: cobra.MaximumNArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			ctx := cmd.Context()
			s, err := a.session()
			if err != nil {
				return err
			}
			run, err := a.findProjectImport(ctx, s, firstArg(args))
			if err != nil {
				return a.withImportHint(ctx, s, err)
			}
			if run.Finished {
				return exitcode.New(exitcode.Refused, fmt.Errorf("the import %s already ended (%s)", run.ID, words(run.Status)))
			}
			if !yes {
				if !a.interactive() {
					return exitcode.Usagef("pass --yes to cancel the import from %s (there is no terminal to ask on)", run.SourceLabel)
				}
				ok, err := a.confirm(fmt.Sprintf("Cancel the import from %s? Projects it already created stay.", run.SourceLabel))
				if err != nil {
					return err
				}
				if !ok {
					return exitcode.Usagef("nothing was cancelled")
				}
			}
			run, err = s.Client.ImportAction(ctx, run.ID, "cancel")
			if err != nil {
				return a.withImportHint(ctx, s, err)
			}
			return a.Printer.Result(run, func(w io.Writer) {
				_, _ = fmt.Fprintf(w, "%s Cancelled the import from %s. Projects it already created stay.\n", a.Printer.Good("✓"), run.SourceLabel)
			})
		},
	}
	cmd.Flags().BoolVar(&yes, "yes", false, "cancel without asking")
	return cmd
}

// withImportHint says how to get a token that may import.
func (a *App) withImportHint(ctx context.Context, s *session, err error) error {
	var apiErr *api.Error
	if a.Printer.JSON || !errors.As(err, &apiErr) {
		return err
	}
	switch {
	case apiErr.Ability == api.APIAbilityProjectsImport:
		abilities := []string{api.APIAbilityRead}
		if me, meErr := s.Client.Me(ctx); meErr == nil && len(me.Token.Abilities) > 0 {
			abilities = slices.Clone(me.Token.Abilities)
		}
		if !slices.Contains(abilities, api.APIAbilityProjectsImport) {
			abilities = append(abilities, api.APIAbilityProjectsImport)
		}
		return fmt.Errorf("%w\n  Sign in again with `launchroom login --abilities %s` and allow \"Import projects\", or use a token with it", err, strings.Join(abilities, ","))
	case apiErr.Code == "token_scope":
		return fmt.Errorf("%w\n  Imports are team-wide: a token limited to one project or service can't import. Sign in with `launchroom login` for a team-wide token", err)
	}
	return err
}
