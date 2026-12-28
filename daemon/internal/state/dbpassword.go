package state

import "slices"

// ---- db_password: change a managed database's password (D180) ----

// dbPasswordEngines are the engines whose password can be changed while they
// run. ClickHouse reads its password only at start, so it needs no task.
var dbPasswordEngines = []DatabaseEngine{EnginePostgres, EngineMySQL, EngineMariaDB, EngineRedis, EngineValkey, EngineMongoDB}

// DbPasswordSpec makes a password the one the service's own login signs in
// with (daemon feature "dbPassword"). It says what is true afterwards, so
// running it twice, or after an attempt whose result was lost, is safe; the
// same task changes a password, puts the old one back and drops the old one
// at the end.
type DbPasswordSpec struct {
	Workload WorkloadID     `json:"workload"`
	Engine   DatabaseEngine `json:"engine"`
	// Password is the sealed TaskToken (purpose "db_password") of the
	// password that is valid afterwards.
	Password Sealed `json:"password"`
	// Other is the sealed TaskToken (purpose "db_password_other") of the other
	// password that may be valid now. It is used to sign in.
	Other Sealed `json:"other"`
	// KeepOther keeps the other password valid too, on engines that know two
	// (MySQL, MariaDB, Redis, Valkey), so apps go on connecting until they
	// restarted. Without it only password is valid afterwards.
	KeepOther bool `json:"keepOther,omitzero"`
}

// TaskType implements TaskSpec.
func (*DbPasswordSpec) TaskType() TaskType { return TaskDbPassword }

// Validate implements TaskSpec.
func (s *DbPasswordSpec) Validate() error {
	var e errs
	e.check("workload", s.Workload)
	e.check("engine", s.Engine)
	if !slices.Contains(dbPasswordEngines, s.Engine) {
		e.addf("engine", "the password of %s can't be changed while it runs", s.Engine)
	}
	e.check("password", s.Password)
	e.check("other", s.Other)
	return e.err()
}

// DBPasswordRefusal is why a password wasn't changed. Nothing changed then.
type DBPasswordRefusal string

// Refusals.
const (
	// DBPasswordLoginRefused: neither password signs in, so it was changed in
	// the database by hand.
	DBPasswordLoginRefused DBPasswordRefusal = "login_refused"
	// DBPasswordRootRefused: the root password of the service (MySQL,
	// MariaDB) doesn't sign in.
	DBPasswordRootRefused DBPasswordRefusal = "root_refused"
)

var dbPasswordRefusals = []string{string(DBPasswordLoginRefused), string(DBPasswordRootRefused)}

// ProtocolSchema implements SchemaDescriber.
func (DBPasswordRefusal) ProtocolSchema() ScalarSchema { return enumSchema(dbPasswordRefusals) }

// Validate checks the value.
func (v DBPasswordRefusal) Validate() error {
	return checkEnum("password refusal", string(v), dbPasswordRefusals)
}

// DbPasswordResult is TaskCompletion.dbPassword, also set for a failed task
// with a refusal. A failed task without one may or may not have changed the
// password.
type DbPasswordResult struct {
	// OtherValid: the other password signs in as well.
	OtherValid bool              `json:"otherValid"`
	Refusal    DBPasswordRefusal `json:"refusal,omitzero"`
}

func (r *DbPasswordResult) validate(e *errs) {
	if r.Refusal != "" {
		e.check("dbPassword.refusal", r.Refusal)
	}
}
