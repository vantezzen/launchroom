package backup

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

// pgClearSQL removes everything of the database's own. The dump brings all
// of it back, extensions included. `pg_restore --clean` can't do this: it
// fails on partitioned tables (a partition's inherited constraints can't be
// dropped on their own) and leaves what was created after the backup, so
// the app's next migration finds tables it wants to create.
const pgClearSQL = `DO $lr$
DECLARE r record;
BEGIN
  FOR r IN SELECT evtname FROM pg_catalog.pg_event_trigger LOOP
    EXECUTE format('DROP EVENT TRIGGER IF EXISTS %I CASCADE', r.evtname);
  END LOOP;
  FOR r IN SELECT pubname FROM pg_catalog.pg_publication LOOP
    EXECUTE format('DROP PUBLICATION IF EXISTS %I CASCADE', r.pubname);
  END LOOP;
  FOR r IN SELECT extname FROM pg_catalog.pg_extension WHERE extname <> 'plpgsql' LOOP
    EXECUTE format('DROP EXTENSION IF EXISTS %I CASCADE', r.extname);
  END LOOP;
  FOR r IN SELECT nspname FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'public') LOOP
    EXECUTE format('DROP SCHEMA IF EXISTS %I CASCADE', r.nspname);
  END LOOP;
  -- public stays, with its owner and privileges. Sequences last: an identity
  -- column's own goes with its table and can't be dropped alone.
  FOR r IN SELECT o.type, o.identity
    FROM pg_catalog.pg_depend d
    LEFT JOIN pg_catalog.pg_class c ON d.classid = 'pg_catalog.pg_class'::pg_catalog.regclass AND c.oid = d.objid
    CROSS JOIN LATERAL pg_catalog.pg_identify_object(d.classid, d.objid, 0) o
    WHERE d.refclassid = 'pg_catalog.pg_namespace'::pg_catalog.regclass AND d.deptype = 'n'
      AND d.refobjid = (SELECT oid FROM pg_catalog.pg_namespace WHERE nspname = 'public')
    ORDER BY CASE c.relkind WHEN 'S' THEN 2 WHEN 'p' THEN 0 ELSE 1 END, c.oid NULLS LAST
  LOOP
    EXECUTE format('DROP %s IF EXISTS %s CASCADE',
      CASE r.type WHEN 'composite type' THEN 'TYPE' WHEN 'statistics object' THEN 'STATISTICS' ELSE r.type END, r.identity);
  END LOOP;
  PERFORM pg_catalog.lo_unlink(oid) FROM pg_catalog.pg_largeobject_metadata;
END
$lr$;
`

// replacePostgres replaces the database's content with the snapshot's dump
// in one transaction: any failure leaves the data as it was. COMMIT is only
// sent once the snapshot was read and converted completely, because psql
// can't tell a stream that broke off from one that ended.
func (e *Engine) replacePostgres(ctx context.Context, r *repo, snapshot, file, id string, env map[string]secret.Secret, tr *tracker, total int64) (int64, error) {
	user, db, pw, err := pgConn(env)
	if err != nil {
		return 0, err
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()

	dumpR, dumpW := io.Pipe()
	counted := &countingWriter{w: dumpW}
	tr.phase(PhaseRestoring, counted.n.Load, total)
	tr.ticking()
	dumpDone := make(chan error, 1)
	go func() {
		err := r.run(ctx, "dump", nil, counted, "dump", snapshot, "/"+file)
		if err != nil {
			_ = dumpW.CloseWithError(errDumpFailed)
		} else {
			_ = dumpW.Close()
		}
		dumpDone <- err
	}()

	sqlR, sqlW := io.Pipe()
	convertDone := make(chan error, 1)
	go func() {
		convert := command{argv: []string{"pg_restore", "--no-owner", "--no-privileges", "--file=-"}}
		res, err := e.o.Docker.ExecStream(ctx, id, docker.ExecOptions{Argv: convert.argv, Stdin: dumpR, Stdout: sqlW})
		_ = dumpR.CloseWithError(errors.New("restore stopped reading"))
		err = execFailure(convert, res, err)
		if derr := <-dumpDone; derr != nil && !errors.Is(derr, context.Canceled) {
			err = derr
		}
		convertDone <- err
		if err != nil {
			_ = sqlW.CloseWithError(err)
			return
		}
		_, _ = io.WriteString(sqlW, "\nCOMMIT;\n")
		_ = sqlW.Close()
	}()

	load := command{
		argv: []string{"psql", "-X", "-q", "-v", "ON_ERROR_STOP=1", "--file=-", "--host=127.0.0.1", "--username=" + user, "--dbname=" + db},
		env:  []string{"PGPASSWORD=" + pw},
	}
	res, err := e.o.Docker.ExecStream(ctx, id, docker.ExecOptions{
		Argv: load.argv, Env: load.env,
		Stdin: io.MultiReader(strings.NewReader("BEGIN;\nSET LOCAL client_min_messages = warning;\n"+pgClearSQL), sqlR),
	})
	_ = sqlR.CloseWithError(errors.New("restore stopped reading"))
	refused := err == nil && res.ExitCode != 0
	if err = execFailure(load, res, err); err != nil {
		cancel()
	}
	// What psql refuses also ends the conversion. Otherwise a broken backup
	// explains the failure better than the end of psql's input does.
	if cerr := <-convertDone; cerr != nil && !refused {
		return 0, cerr
	}
	if err != nil {
		return 0, err
	}
	return counted.n.Load(), nil
}

func execFailure(cmd command, res docker.ExecResult, err error) error {
	switch {
	case err != nil:
		return fmt.Errorf("backup: running %s: %w", cmd.argv[0], err)
	case res.ExitCode == exitKilled:
		return errDatabaseKilled
	case res.ExitCode != 0:
		return fmt.Errorf("backup: %s exited with code %d: %s", cmd.argv[0], res.ExitCode, cmd.masked(res.Stderr))
	}
	return nil
}
