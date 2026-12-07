package objectcopy

import (
	"errors"
	"fmt"
	"net"
	"net/http"
	"sync"
)

// checkDisk refuses to start when the server has less than need free.
func checkDisk(o Options, need int64, what string) error {
	if o.Free == nil {
		return nil
	}
	if free, ok := o.Free(); ok && free < need {
		return fmt.Errorf("not enough disk space on this server: %s plus room to spare (%s in all), %s are free", what, humanBytes(need), humanBytes(free))
	}
	return nil
}

// diskWatch rechecks the free space every GiB a copy writes.
type diskWatch struct {
	o       Options
	mu      sync.Mutex
	pending int64
}

func (d *diskWatch) wrote(n int64) error {
	if d.o.Free == nil {
		return nil
	}
	d.mu.Lock()
	d.pending += n
	due := d.pending >= diskEvery
	if due {
		d.pending = 0
	}
	d.mu.Unlock()
	if !due {
		return nil
	}
	if free, ok := d.o.Free(); ok && free < diskMargin {
		return fmt.Errorf("not enough disk space on this server: less than %s free, so the copy stopped. Free some space and run it again", humanBytes(diskMargin))
	}
	return nil
}

// isRemoteTransient: a download that broke off, timed out or answered
// with a server error or a throttle.
func isRemoteTransient(err error) bool {
	var fe *fetchError
	if errors.As(err, &fe) {
		return true
	}
	var se *statusError
	if errors.As(err, &se) {
		return se.code == http.StatusTooManyRequests || se.code >= 500
	}
	var ne net.Error
	return errors.As(err, &ne)
}
