package api

import (
	"context"
	"net/http"
)

// Project imports from another platform (docs/25-imports.md, D134). Every
// route needs the team-wide ability `projects:import`; a token limited to
// one project or service is refused. The data imports of one service
// (`launchroom db import`) are transfers.go's ImportRun.

// ImportPlatform is a platform launchroom imports from, with where its
// token lives (GET /import-platforms).
type ImportPlatform struct {
	Kind               string   `json:"kind"`
	Label              string   `json:"label"`
	Group              string   `json:"group"`
	Available          bool     `json:"available"`
	Summary            string   `json:"summary"`
	NeedsBaseURL       bool     `json:"needsBaseUrl"`
	BaseURLPlaceholder *string  `json:"baseUrlPlaceholder"`
	TokenLabel         string   `json:"tokenLabel"`
	TokenWhere         string   `json:"tokenWhere"`
	Scopes             []string `json:"scopes"`
	ReadOnly           string   `json:"readOnly"`
	Prerequisite       *string  `json:"prerequisite,omitempty"`
	TokenNote          *string  `json:"tokenNote,omitempty"`
	TokenCommand       *string  `json:"tokenCommand,omitempty"`
	ScopeLabel         *string  `json:"scopeLabel,omitempty"`
	ScopeHint          *string  `json:"scopeHint,omitempty"`
	ScopePlaceholder   *string  `json:"scopePlaceholder,omitempty"`
	Docs               string   `json:"docs,omitempty"`
}

// ImportSource is a connected platform (its token is never sent back).
type ImportSource struct {
	ID                  string  `json:"id"`
	Kind                string  `json:"kind"`
	Label               string  `json:"label"`
	Account             *string `json:"account"`
	BaseURL             *string `json:"baseUrl"`
	Keep                bool    `json:"keep"`
	Connected           bool    `json:"connected"`
	AllowPrivateNetwork bool    `json:"allowPrivateNetwork"`
	VerifiedAt          *string `json:"verifiedAt"`
	LastError           *string `json:"lastError"`
}

// MissingScope is a permission the platform token lacks.
type MissingScope struct {
	Scope  string `json:"scope"`
	Reason string `json:"reason"`
}

// ImportDiscovery is the reading of the source.
type ImportDiscovery struct {
	Phase         *string        `json:"phase"`
	Done          int            `json:"done"`
	Total         *int           `json:"total"`
	ResumeAt      *string        `json:"resumeAt"`
	Failure       *string        `json:"failure"`
	MissingScopes []MissingScope `json:"missingScopes"`
	Reconnect     bool           `json:"reconnect"`
}

// ImportProgress are a started import's counters.
type ImportProgress struct {
	ProjectsTotal int     `json:"projectsTotal"`
	ProjectsReady int     `json:"projectsReady"`
	BytesExpected int64   `json:"bytesExpected"`
	BytesCopied   int64   `json:"bytesCopied"`
	Issues        int     `json:"issues"`
	ResumedAt     *string `json:"resumedAt"`
}

// ImportItem is one row of a started import: a project, environment,
// database, volume or domain.
type ImportItem struct {
	ID            string   `json:"id"`
	Kind          string   `json:"kind"`
	Key           string   `json:"key"`
	Label         string   `json:"label"`
	Detail        *string  `json:"detail"`
	Step          string   `json:"step"`
	Steps         []string `json:"steps"`
	Status        string   `json:"status"`
	FailedStep    *string  `json:"failedStep"`
	Message       *string  `json:"message"`
	ExpectedBytes *int64   `json:"expectedBytes"`
	CopiedBytes   *int64   `json:"copiedBytes"`
	Attempts      int      `json:"attempts"`
	StartedAt     *string  `json:"startedAt"`
	FinishedAt    *string  `json:"finishedAt"`
	Href          *string  `json:"href"`
	Question      *string  `json:"question"`
	ResumeAt      *string  `json:"resumeAt"`
	CanRetry      bool     `json:"canRetry"`
	CanSkip       bool     `json:"canSkip"`
	SkipWarning   *string  `json:"skipWarning"`
	CanCopyLatest bool     `json:"canCopyLatest"`
	CanUpload     bool     `json:"canUpload,omitempty"`
}

// ImportRunProject is one planned project with its rows.
type ImportRunProject struct {
	Key          string       `json:"key"`
	Name         string       `json:"name"`
	ProjectID    *string      `json:"projectId"`
	Href         *string      `json:"href"`
	Project      ImportItem   `json:"project"`
	Environments []ImportItem `json:"environments"`
	Databases    []ImportItem `json:"databases"`
	Volumes      []ImportItem `json:"volumes"`
	Domains      []ImportItem `json:"domains"`
}

// Items are the project's rows, the project first.
func (p ImportRunProject) Items() []ImportItem {
	out := []ImportItem{p.Project}
	for _, group := range [][]ImportItem{p.Environments, p.Databases, p.Volumes, p.Domains} {
		out = append(out, group...)
	}
	return out
}

// ImportServer is a server the import can place projects on.
type ImportServer struct {
	ID           string  `json:"id"`
	Name         string  `json:"name"`
	FreeMemoryMb *int    `json:"freeMemoryMb,omitempty"`
	FreeDiskMb   *int    `json:"freeDiskMb,omitempty"`
	Platform     *string `json:"platform,omitempty"`
	PublicIP     *string `json:"publicIp,omitempty"`
}

// ImportRepository is a repository pick_repository can name.
type ImportRepository struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// NeedsYouAnswer is a question's answer (a pasted value only as a sealed
// reference, never the value).
type NeedsYouAnswer struct {
	QuestionID   string  `json:"questionId"`
	Choice       string  `json:"choice"`
	ValueRef     *string `json:"valueRef,omitempty"`
	Text         *string `json:"text,omitempty"`
	ServerID     *string `json:"serverId,omitempty"`
	RepositoryID *string `json:"repositoryId,omitempty"`
}

// NeedsYouQuestion is something only the person can decide (docs/25 §5).
type NeedsYouQuestion struct {
	ID         string          `json:"id"`
	Type       string          `json:"type"`
	Wait       string          `json:"wait"`
	Subject    string          `json:"subject"`
	Title      string          `json:"title"`
	Choices    []string        `json:"choices"`
	Project    *string         `json:"project,omitempty"`
	Detail     *string         `json:"detail,omitempty"`
	Answer     *NeedsYouAnswer `json:"answer,omitempty"`
	Variable   *string         `json:"variable,omitempty"`
	Service    *string         `json:"service,omitempty"`
	Suggestion *string         `json:"suggestion,omitempty"`
	Servers    []ImportServer  `json:"servers,omitempty"`
	Unlock     *string         `json:"unlock,omitempty"`
	Registry   *string         `json:"registry,omitempty"`
	MountPath  *string         `json:"mountPath,omitempty"`
	Extension  *string         `json:"extension,omitempty"`
	Command    *string         `json:"command,omitempty"`
	Repository *string         `json:"repository,omitempty"`
}

// Open reports whether the question still needs an answer: none given and
// its type has no default (name_taken and domain_taken have one).
func (q NeedsYouQuestion) Open() bool {
	return q.Answer == nil && q.Type != NeedsYouTypeNameTaken && q.Type != NeedsYouTypeDomainTaken
}

// ImportDoneRow is one line of an ended import's summary.
type ImportDoneRow struct {
	Tone   string  `json:"tone"`
	Title  string  `json:"title"`
	Detail *string `json:"detail"`
	Href   *string `json:"href"`
}

// ImportDone is an ended import's summary.
type ImportDone struct {
	Tone            string          `json:"tone"`
	Title           string          `json:"title"`
	Rows            []ImportDoneRow `json:"rows"`
	StaysAtSource   []string        `json:"staysAtSource"`
	DomainsToSwitch int             `json:"domainsToSwitch"`
	TokenDeleted    bool            `json:"tokenDeleted"`
	RevokeHint      string          `json:"revokeHint"`
}

// ProjectImport is an import: the reading, then the run with its rows and
// the questions it waits on (GET /import-runs/{run}).
type ProjectImport struct {
	ID          string             `json:"id"`
	Status      string             `json:"status"`
	Finished    bool               `json:"finished"`
	SourceKind  string             `json:"sourceKind"`
	SourceLabel string             `json:"sourceLabel"`
	Account     *string            `json:"account"`
	Source      *ImportSource      `json:"source"`
	CreatedAt   string             `json:"createdAt"`
	StartedAt   *string            `json:"startedAt"`
	FinishedAt  *string            `json:"finishedAt"`
	Error       *string            `json:"error"`
	URL         string             `json:"url"`
	Discovery   *ImportDiscovery   `json:"discovery"`
	Progress    *ImportProgress    `json:"progress"`
	Projects    []ImportRunProject `json:"projects"`
	Questions   []NeedsYouQuestion `json:"questions"`
	Done        *ImportDone        `json:"done"`
}

// ProjectImportSummary is one import in the list (GET /import-runs).
type ProjectImportSummary struct {
	ID            string  `json:"id"`
	Status        string  `json:"status"`
	Finished      bool    `json:"finished"`
	SourceKind    string  `json:"sourceKind"`
	SourceLabel   string  `json:"sourceLabel"`
	ProjectsTotal int     `json:"projectsTotal"`
	ProjectsReady int     `json:"projectsReady"`
	CreatedAt     string  `json:"createdAt"`
	StartedAt     *string `json:"startedAt"`
	FinishedAt    *string `json:"finishedAt"`
	Href          string  `json:"href"`
}

// ImportInventoryService is an app, worker or cron read at the source.
type ImportInventoryService struct {
	Ref         string   `json:"ref"`
	Name        string   `json:"name"`
	Kind        string   `json:"kind"`
	Repository  *string  `json:"repository"`
	Branch      *string  `json:"branch"`
	Image       *string  `json:"image"`
	Schedule    *string  `json:"schedule"`
	Replicas    *int     `json:"replicas"`
	Domains     []string `json:"domains"`
	Unsupported []string `json:"unsupported"`
}

// ImportInventoryDatabase is a database read at the source.
type ImportInventoryDatabase struct {
	Ref        string   `json:"ref"`
	Name       string   `json:"name"`
	Engine     string   `json:"engine"`
	Version    *string  `json:"version"`
	Databases  []string `json:"databases"`
	SizeBytes  *int64   `json:"sizeBytes"`
	Reachable  bool     `json:"reachable"`
	Unlock     *string  `json:"unlock"`
	HasBackups bool     `json:"hasBackups"`
}

// ImportInventoryEnvironment is an environment read at the source.
type ImportInventoryEnvironment struct {
	Ref        string                    `json:"ref"`
	Name       string                    `json:"name"`
	Production bool                      `json:"production"`
	Ephemeral  bool                      `json:"ephemeral"`
	Services   []ImportInventoryService  `json:"services"`
	Databases  []ImportInventoryDatabase `json:"databases"`
}

// ImportInventoryProject is a project read at the source.
type ImportInventoryProject struct {
	Ref          string                       `json:"ref"`
	Name         string                       `json:"name"`
	Chosen       bool                         `json:"chosen"`
	Environments []ImportInventoryEnvironment `json:"environments"`
}

// ImportInventory is what launchroom read at the source: names, kinds and
// flags, never a value.
type ImportInventory struct {
	Source   string                   `json:"source"`
	Account  string                   `json:"account"`
	ReadAt   string                   `json:"readAt"`
	Projects []ImportInventoryProject `json:"projects"`
	Warnings []string                 `json:"warnings"`
}

// ImportPlanStats are the plan's counts.
type ImportPlanStats struct {
	Projects      int   `json:"projects"`
	Environments  int   `json:"environments"`
	Apps          int   `json:"apps"`
	Databases     int   `json:"databases"`
	Crons         int   `json:"crons"`
	Volumes       int   `json:"volumes"`
	Domains       int   `json:"domains"`
	ExpectedBytes int64 `json:"expectedBytes"`
	Unchanged     int   `json:"unchanged"`
	Imported      int   `json:"imported"`
}

// ImportChoices are what the person chose to import.
type ImportChoices struct {
	Everything  bool              `json:"everything"`
	Projects    []string          `json:"projects"`
	LeaveOut    []string          `json:"leaveOut"`
	ImportAgain []string          `json:"importAgain"`
	Names       map[string]string `json:"names"`
	Answers     []NeedsYouAnswer  `json:"answers"`
}

// ImportPlanService is a service of a planned project.
type ImportPlanService struct {
	Key    string   `json:"key"`
	Name   string   `json:"name"`
	Kind   string   `json:"kind"`
	Parent *string  `json:"parent"`
	Notes  []string `json:"notes"`
}

// ImportPlanProject is a launchroom project the import creates.
type ImportPlanProject struct {
	Key            string              `json:"key"`
	Name           string              `json:"name"`
	SourceProjects []string            `json:"sourceProjects"`
	JoinedBecause  *string             `json:"joinedBecause"`
	Services       []ImportPlanService `json:"services"`
	Notes          []string            `json:"notes"`
	Fits           bool                `json:"fits"`
	ServerName     *string             `json:"serverName"`
	MemoryMb       int                 `json:"memoryMb"`
	DiskMb         int                 `json:"diskMb"`
	Problems       []string            `json:"problems"`
}

// ImportPlanEnvironment is a persistent environment the import creates.
type ImportPlanEnvironment struct {
	Key     string   `json:"key"`
	Project string   `json:"project"`
	Name    string   `json:"name"`
	Source  string   `json:"source"`
	Notes   []string `json:"notes"`
}

// PlannedService is one source service and what the plan does with it.
type PlannedService struct {
	Ref           string  `json:"ref"`
	Name          string  `json:"name"`
	SourceProject string  `json:"sourceProject"`
	Status        string  `json:"status"`
	Database      bool    `json:"database,omitempty"`
	Project       *string `json:"project,omitempty"`
	Key           *string `json:"key,omitempty"`
	Reason        *string `json:"reason,omitempty"`
}

// ImportPlanDataItem is one database whose data the import copies.
type ImportPlanDataItem struct {
	Key            string  `json:"key"`
	Project        string  `json:"project"`
	Service        string  `json:"service"`
	Source         string  `json:"source"`
	Path           string  `json:"path"`
	SourceDatabase *string `json:"sourceDatabase"`
	TargetDatabase *string `json:"targetDatabase"`
	Unlock         *string `json:"unlock"`
	ExpectedBytes  *int64  `json:"expectedBytes"`
	Question       *string `json:"question"`
	Environment    *string `json:"environment"`
}

// PlannedDomain is a domain the import adds.
type PlannedDomain struct {
	Key         string  `json:"key"`
	Project     string  `json:"project"`
	Service     string  `json:"service"`
	Hostname    string  `json:"hostname"`
	Source      string  `json:"source"`
	DNSAtSource bool    `json:"dnsAtSource,omitempty"`
	RedirectTo  *string `json:"redirectTo,omitempty"`
}

// ImportPlan is the plan for the current choices.
type ImportPlan struct {
	Run          string                  `json:"run"`
	Status       string                  `json:"status"`
	CanStart     bool                    `json:"canStart"`
	StartBlocked *string                 `json:"startBlocked"`
	Stats        ImportPlanStats         `json:"stats"`
	Choices      ImportChoices           `json:"choices"`
	Projects     []ImportPlanProject     `json:"projects"`
	Environments []ImportPlanEnvironment `json:"environments"`
	Items        []PlannedService        `json:"items"`
	Data         []ImportPlanDataItem    `json:"data"`
	Domains      []PlannedDomain         `json:"domains"`
	Questions    []NeedsYouQuestion      `json:"questions"`
	Warnings     []string                `json:"warnings"`
	Servers      []ImportServer          `json:"servers"`
	Repositories []ImportRepository      `json:"repositories"`
}

// ConnectImportSourceRequest is POST /import-sources. Token is the
// platform's token: sent once, never printed or stored by the CLI.
type ConnectImportSourceRequest struct {
	Kind                string  `json:"kind"`
	Token               string  `json:"token"`
	BaseURL             *string `json:"baseUrl,omitempty"`
	AllowPrivateNetwork bool    `json:"allowPrivateNetwork,omitempty"`
	Keep                bool    `json:"keep,omitempty"`
	Scope               *string `json:"scope,omitempty"`
}

// SaveImportChoicesRequest is PUT /import-runs/{run}/choices.
type SaveImportChoicesRequest struct {
	Everything bool     `json:"everything"`
	Projects   []string `json:"projects,omitempty"`
	LeaveOut   []string `json:"leaveOut,omitempty"`
}

// AnswerImportQuestionRequest is POST /import-runs/{run}/answers. Value is
// a pasted secret: sealed by the dashboard, never echoed.
type AnswerImportQuestionRequest struct {
	QuestionID   string  `json:"questionId"`
	Choice       string  `json:"choice"`
	Value        *string `json:"value,omitempty"`
	Text         *string `json:"text,omitempty"`
	ServerID     *string `json:"serverId,omitempty"`
	RepositoryID *string `json:"repositoryId,omitempty"`
}

// SkipImportItemRequest is POST …/items/{item}/skip.
type SkipImportItemRequest struct {
	Confirmed bool `json:"confirmed"`
}

// ImportPlatforms is GET /import-platforms.
func (c *Client) ImportPlatforms(ctx context.Context) ([]ImportPlatform, error) {
	var p []ImportPlatform
	return p, get(ctx, c, "/import-platforms", nil, &p, nil)
}

// ConnectImportSource verifies the token, keeps it sealed and starts
// reading the platform.
func (c *Client) ConnectImportSource(ctx context.Context, body ConnectImportSourceRequest) (ProjectImport, error) {
	var r ProjectImport
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-sources", body: body, idempotent: true}, &r, nil)
}

// ImportFromSource starts another import from a kept source.
func (c *Client) ImportFromSource(ctx context.Context, sourceID string) (ProjectImport, error) {
	var r ProjectImport
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-sources/" + seg(sourceID) + "/runs", idempotent: true}, &r, nil)
}

// ProjectImports is GET /import-runs (the newest 50, newest first).
func (c *Client) ProjectImports(ctx context.Context) ([]ProjectImportSummary, error) {
	var r []ProjectImportSummary
	return r, get(ctx, c, "/import-runs", nil, &r, nil)
}

// ProjectImport is GET /import-runs/{run}.
func (c *Client) ProjectImport(ctx context.Context, id string) (ProjectImport, error) {
	var r ProjectImport
	return r, get(ctx, c, "/import-runs/"+seg(id), nil, &r, nil)
}

// ImportInventory is GET /import-runs/{run}/inventory.
func (c *Client) ImportInventory(ctx context.Context, id string) (ImportInventory, error) {
	var r ImportInventory
	return r, get(ctx, c, "/import-runs/"+seg(id)+"/inventory", nil, &r, nil)
}

// ImportPlan is GET /import-runs/{run}/plan.
func (c *Client) ImportPlan(ctx context.Context, id string) (ImportPlan, error) {
	var r ImportPlan
	return r, get(ctx, c, "/import-runs/"+seg(id)+"/plan", nil, &r, nil)
}

// SaveImportChoices recomputes the plan for new choices.
func (c *Client) SaveImportChoices(ctx context.Context, id string, body SaveImportChoicesRequest) (ImportPlan, error) {
	var r ImportPlan
	return r, c.do(ctx, request{method: http.MethodPut, path: "/import-runs/" + seg(id) + "/choices", body: body}, &r, nil)
}

// AnswerImportQuestion answers a Needs-you question; the plan comes back.
func (c *Client) AnswerImportQuestion(ctx context.Context, id string, body AnswerImportQuestionRequest) (ImportPlan, error) {
	var r ImportPlan
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-runs/" + seg(id) + "/answers", body: body}, &r, nil)
}

// ImportAction is POST /import-runs/{run}/{start|discover|cancel}.
func (c *Client) ImportAction(ctx context.Context, id, action string) (ProjectImport, error) {
	var r ProjectImport
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-runs/" + seg(id) + "/" + action, idempotent: action == "start"}, &r, nil)
}

// RetryImportItem retries a failed row from the step that failed.
func (c *Client) RetryImportItem(ctx context.Context, runID, itemID string) (ProjectImport, error) {
	var r ProjectImport
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-runs/" + seg(runID) + "/items/" + seg(itemID) + "/retry"}, &r, nil)
}

// SkipImportItem skips a row (a database needs confirmed).
func (c *Client) SkipImportItem(ctx context.Context, runID, itemID string, confirmed bool) (ProjectImport, error) {
	var r ProjectImport
	return r, c.do(ctx, request{method: http.MethodPost, path: "/import-runs/" + seg(runID) + "/items/" + seg(itemID) + "/skip", body: SkipImportItemRequest{Confirmed: confirmed}}, &r, nil)
}
