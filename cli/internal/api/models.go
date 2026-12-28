package api

import "encoding/json"

// Token is the API token of the current request (GET /me).
type Token struct {
	ID        string   `json:"id"`
	Name      string   `json:"name"`
	Abilities []string `json:"abilities"`
	// FullAccess: the token has every ability its role allows, including
	// ones added after it was created (D113). Abilities is that list now,
	// as the API computes it.
	FullAccess bool    `json:"fullAccess"`
	ExpiresAt  *string `json:"expiresAt"`
	LastUsedAt *string `json:"lastUsedAt"`
	Client     string  `json:"client"`
}

// User is the token's owner.
type User struct {
	Name  string `json:"name"`
	Email string `json:"email"`
}

// Team is the team a token is bound to.
type Team struct {
	ID   string `json:"id"`
	Name string `json:"name"`
	Role string `json:"role,omitempty"`
}

// Me is GET /me.
type Me struct {
	Token Token `json:"token"`
	User  User  `json:"user"`
	Team  Team  `json:"team"`
	// Scope is the project or service a scoped token is limited to (nil:
	// every project of the team, or a dashboard older than D112).
	Scope *TokenScope `json:"scope"`
}

// EnvironmentRef is an environment inside a project listing.
type EnvironmentRef struct {
	ID   string `json:"id"`
	Name string `json:"name"`
	Slug string `json:"slug"`
	Kind string `json:"kind"`
}

// Project is a project of the token's team.
type Project struct {
	ID           string           `json:"id"`
	Name         string           `json:"name"`
	Slug         string           `json:"slug"`
	CreatedAt    string           `json:"createdAt"`
	Environments []EnvironmentRef `json:"environments"`
}

// Environment is one environment of a project.
type Environment struct {
	ID               string `json:"id"`
	ProjectID        string `json:"projectId"`
	Name             string `json:"name"`
	Slug             string `json:"slug"`
	Kind             string `json:"kind"`
	Revision         *int   `json:"revision"`
	AutoDeployPaused bool   `json:"autoDeployPaused"`
	DashboardURL     string `json:"dashboardUrl"`
}

// Commit is the commit a deployment builds.
type Commit struct {
	Sha      string  `json:"sha"`
	ShortSha string  `json:"shortSha"`
	Message  *string `json:"message"`
	Author   *string `json:"author"`
	Ref      *string `json:"ref"`
}

// Failure explains a failed deployment.
type Failure struct {
	Class   *string `json:"class"`
	Message *string `json:"message"`
	// Title is the outcome in a few words ("Build failed").
	Title *string `json:"title"`
	// Hint is what to do next for any failure of this class.
	Hint *string `json:"hint"`
}

// Deployment is one deployment of a service in an environment.
type Deployment struct {
	ID            string   `json:"id"`
	EnvironmentID string   `json:"environmentId"`
	ServiceID     string   `json:"serviceId"`
	ServiceName   string   `json:"serviceName"`
	Status        string   `json:"status"`
	Finished      bool     `json:"finished"`
	Trigger       string   `json:"trigger"`
	Commit        *Commit  `json:"commit"`
	Failure       *Failure `json:"failure"`
	QueuedAt      string   `json:"queuedAt"`
	StartedAt     *string  `json:"startedAt"`
	FinishedAt    *string  `json:"finishedAt"`
	DashboardURL  string   `json:"dashboardUrl"`
	// Checks is the CI checks wait of a push (D111); nil when it didn't wait.
	Checks *DeploymentChecks `json:"checks,omitempty"`
}

// DeploymentChecks is a push waiting (or that waited) for its commit's checks.
type DeploymentChecks struct {
	State     string        `json:"state"`
	Since     string        `json:"since"`
	Deadline  string        `json:"deadline"`
	Checks    []CommitCheck `json:"checks,omitempty"`
	SkippedBy *string       `json:"skippedBy,omitempty"`
	Problem   *string       `json:"problem,omitempty"`
	CheckedAt *string       `json:"checkedAt,omitempty"`
}

// CommitCheck is one CI check of the commit.
type CommitCheck struct {
	Name  string  `json:"name"`
	State string  `json:"state"`
	URL   *string `json:"url"`
}

// WaitingForChecks reports whether the deployment waits for CI checks.
func (d Deployment) WaitingForChecks() bool {
	return d.Checks != nil && d.Checks.State == CheckGateStateWaiting
}

// Failed reports whether a finished deployment did not go live.
func (d Deployment) Failed() bool {
	return d.Finished && (d.Status == DeploymentStatusFailed || d.Status == DeploymentStatusCancelled)
}

// Service statuses besides the deployment statuses (ServiceResource.status).
const (
	ServiceStatusLive        = "live"
	ServiceStatusStopped     = "stopped"
	ServiceStatusNotDeployed = "not_deployed"
)

// Service is a service in one environment.
type Service struct {
	ID               string      `json:"id"`
	EnvironmentID    string      `json:"environmentId"`
	Name             string      `json:"name"`
	Slug             string      `json:"slug"`
	Kind             string      `json:"kind"`
	Status           string      `json:"status"`
	ActiveDeployment *Deployment `json:"activeDeployment"`
	LatestDeployment *Deployment `json:"latestDeployment"`
	URLs             []string    `json:"urls"`
	DashboardURL     string      `json:"dashboardUrl"`
	// Volumes are the service's volumes, when the dashboard lists them.
	Volumes []VolumeRef `json:"volumes,omitempty"`
	// StoppedAt is when the service was stopped (nil: it isn't).
	StoppedAt *string `json:"stoppedAt,omitempty"`
	// ReplicaHint is the CPU-bound hint, while the dashboard shows it (D153).
	ReplicaHint *ReplicaHint `json:"replicaHint,omitempty"`
}

// ReplicaHint says a service could use another replica; the dashboard
// stages it (Add a replica).
type ReplicaHint struct {
	Title    string `json:"title"`
	Detail   string `json:"detail"`
	Replicas int    `json:"replicas"`
	Since    string `json:"since"`
}

// ServiceActionResult is POST …/services/{svc}/stop|start|restart: the
// service afterwards and the deployments the action started.
type ServiceActionResult struct {
	Service     Service      `json:"service"`
	Deployments []Deployment `json:"deployments"`
}

// DeployResult is POST /environments/{env}/deploy.
type DeployResult struct {
	Revision    int          `json:"revision"`
	Deployments []Deployment `json:"deployments"`
}

// LogLine is one line of a deployment's log.
type LogLine struct {
	Number  int     `json:"number"`
	Time    string  `json:"time"`
	Stream  string  `json:"stream"`
	Text    string  `json:"text"`
	Section string  `json:"section"`
	Step    *string `json:"step"`
}

// DeploymentLinesEvent is the `lines` event of a deployment's log stream.
type DeploymentLinesEvent struct {
	Lines  []LogLine `json:"lines"`
	Cursor int       `json:"cursor"`
}

// DeploymentStatusEvent is the `status` event of a deployment's log stream.
type DeploymentStatusEvent struct {
	Status   string `json:"status"`
	Finished bool   `json:"finished"`
}

// EnvironmentLinesEvent is the `lines` event of an environment's log stream.
type EnvironmentLinesEvent struct {
	Entries []LogEntry `json:"entries"`
	Cursor  int        `json:"cursor"`
}

// LogEntry is one line of an environment's logs.
type LogEntry struct {
	ID           string  `json:"id"`
	Time         string  `json:"time"`
	Level        string  `json:"level"`
	Source       string  `json:"source"`
	Service      string  `json:"service"`
	ServiceID    *string `json:"serviceId"`
	Replica      *string `json:"replica"`
	Server       *string `json:"server"`
	DeploymentID *string `json:"deploymentId"`
	Stream       string  `json:"stream"`
	Message      string  `json:"message"`
}

// LogMeta is the pagination of a log page.
type LogMeta struct {
	Cursor    int  `json:"cursor"`
	HasMore   bool `json:"hasMore"`
	Finished  bool `json:"finished"`
	Truncated bool `json:"truncated"`
}

// VariableTarget is where a variable applies.
type VariableTarget struct {
	EnvironmentID *string `json:"environmentId"`
	AllPreviews   bool    `json:"allPreviews"`
	BranchPattern *string `json:"branchPattern"`
}

// Variable is a variable row of a service in an environment. Secret
// values are never part of a listing (Value is nil).
type Variable struct {
	ID         string           `json:"id"`
	Key        string           `json:"key"`
	Type       string           `json:"type"`
	Value      *string          `json:"value"`
	Targets    []VariableTarget `json:"targets"`
	Connection bool             `json:"connection"`
	Editable   bool             `json:"editable"`
}

// ResolvedEnv is GET …/env: the resolved variables of a service.
type ResolvedEnv struct {
	Variables map[string]string `json:"variables"`
	Withheld  []string          `json:"withheld"`
	Revision  *int              `json:"revision"`
	// WithheldReason is why Withheld isn't empty; nil from dashboards before
	// it existed.
	WithheldReason *string `json:"withheldReason"`
}

// LoginSession is POST /cli/sessions.
type LoginSession struct {
	DeviceCode              string `json:"deviceCode"`
	UserCode                string `json:"userCode"`
	VerificationURL         string `json:"verificationUrl"`
	VerificationURLComplete string `json:"verificationUrlComplete"`
	ExpiresIn               int    `json:"expiresIn"`
	Interval                int    `json:"interval"`
}

// LoginToken is the approved result of POST /cli/sessions/token.
type LoginToken struct {
	Token     string   `json:"token"`
	ExpiresAt string   `json:"expiresAt"`
	Team      Team     `json:"team"`
	Abilities []string `json:"abilities"`
	// FullAccess: see Token.FullAccess.
	FullAccess bool `json:"fullAccess"`
	User       User `json:"user"`
}

// envelope is {"data": …, "meta": …}.
type envelope struct {
	Data json.RawMessage `json:"data"`
	Meta json.RawMessage `json:"meta"`
}

// ListMeta is the cursor of a list response.
type ListMeta struct {
	NextCursor *string `json:"nextCursor"`
}

// ConfigExport is GET …/config: the environment as launchroom.json
// (docs/18 §4).
type ConfigExport struct {
	Path     string `json:"path"`
	Content  string `json:"content"`
	Revision *int   `json:"revision"`
}

// ConfigExcerptLine is one line of the file around a problem.
type ConfigExcerptLine struct {
	Number int    `json:"number"`
	Text   string `json:"text"`
}

// ConfigProblem is one problem of a launchroom.json, with its position.
type ConfigProblem struct {
	Message string              `json:"message"`
	Line    *int                `json:"line"`
	Column  *int                `json:"column"`
	Path    *string             `json:"path"`
	Hint    *string             `json:"hint"`
	Excerpt []ConfigExcerptLine `json:"excerpt"`
}

// ChangeItem is one staged change a launchroom.json would produce.
type ChangeItem struct {
	Path      string  `json:"path"`
	Kind      string  `json:"kind"`
	Effect    string  `json:"effect"`
	Label     string  `json:"label"`
	ServiceID *string `json:"serviceId"`
	Before    *string `json:"before"`
	After     *string `json:"after"`
}

// ConfigCheck is POST …/config/validate and …/config/diff.
type ConfigCheck struct {
	Valid    bool            `json:"valid"`
	Errors   []ConfigProblem `json:"errors"`
	Warnings []ConfigProblem `json:"warnings"`
	Ignored  []ConfigProblem `json:"ignored"`
	Changes  []ChangeItem    `json:"changes"`
}

// SecurityServiceRef is where a finding or package runs (docs/22 §11).
type SecurityServiceRef struct {
	ID              string `json:"id"`
	Name            string `json:"name"`
	ProjectName     string `json:"projectName"`
	EnvironmentName string `json:"environmentName"`
	Href            string `json:"href"`
}

// SecurityFinding is one item of GET /security/findings.
type SecurityFinding struct {
	ID             string             `json:"id"`
	Href           string             `json:"href"`
	Advisory       string             `json:"advisory"`
	Title          *string            `json:"title"`
	Severity       string             `json:"severity"`
	KnownExploited bool               `json:"knownExploited"`
	Package        string             `json:"package"`
	Version        string             `json:"version"`
	FixedVersion   *string            `json:"fixedVersion"`
	Level          string             `json:"level"`
	Reasons        []string           `json:"reasons"`
	Status         string             `json:"status"`
	Service        SecurityServiceRef `json:"service"`
}

// InventoryUse is one version of a package and where it runs.
type InventoryUse struct {
	Version  string               `json:"version"`
	Scope    string               `json:"scope"`
	Services []SecurityServiceRef `json:"services"`
	Findings []SecurityFinding    `json:"findings"`
}

// InventoryPackage groups versions of a package.
type InventoryPackage struct {
	Name      string         `json:"name"`
	Ecosystem string         `json:"ecosystem"`
	Versions  []InventoryUse `json:"versions"`
}

// InventorySearch is GET /security/inventory?q=.
type InventorySearch struct {
	Query     string             `json:"query"`
	Packages  []InventoryPackage `json:"packages"`
	Truncated bool               `json:"truncated"`
}
