package backup

import (
	"bufio"
	"io"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// mysqlClearSQL drops the database's tables and views before a restore in
// place: a dump only drops what it holds, so tables created after the backup
// would stay and break the app's next migration. The database itself stays,
// with its character set.
const mysqlClearSQL = `SET SESSION group_concat_max_len = 16777216;
SET FOREIGN_KEY_CHECKS = 0;
SELECT COALESCE(CONCAT('DROP VIEW IF EXISTS ', GROUP_CONCAT(CONCAT('` + "`', REPLACE(table_name, '`', '``'), '`" + `'))), 'DO 0') INTO @lr_clear FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'VIEW';
PREPARE lr_clear FROM @lr_clear;
EXECUTE lr_clear;
SELECT COALESCE(CONCAT('DROP TABLE IF EXISTS ', GROUP_CONCAT(CONCAT('` + "`', REPLACE(table_name, '`', '``'), '`" + `'))), 'DO 0') INTO @lr_clear FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE';
PREPARE lr_clear FROM @lr_clear;
EXECUTE lr_clear;
DEALLOCATE PREPARE lr_clear;
SET FOREIGN_KEY_CHECKS = 1;
`

// replacing is the dump with what empties the database before it, once the
// dump's first bytes arrived: a backup that can't be read empties nothing.
func replacing(engine state.DatabaseEngine, dump io.Reader) (io.Reader, error) {
	if engine != state.EngineMySQL && engine != state.EngineMariaDB {
		return dump, nil
	}
	buffered := bufio.NewReader(dump)
	if _, err := buffered.Peek(1); err != nil {
		return nil, err
	}
	return io.MultiReader(strings.NewReader(mysqlClearSQL), buffered), nil
}
