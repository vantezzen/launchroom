package build

import (
	"context"
	"testing"
	"testing/synctest"
	"time"
)

func TestTakeSlot(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		slots, preempt := make(chan struct{}, 1), make(chan struct{})
		waits := 0
		waiting := func() { waits++ }
		if err := takeSlot(t.Context(), slots, preempt, waiting); err != nil || waits != 0 {
			t.Fatalf("free slot: %v, waited %d times", err, waits)
		}
		// A scan holds the slot and gives it back when asked, once.
		asked := 0
		go func() {
			<-preempt
			asked++
			time.Sleep(time.Second)
			<-slots
		}()
		if err := takeSlot(t.Context(), slots, preempt, waiting); err != nil || waits != 1 || asked != 1 {
			t.Fatalf("scan in the slot: %v, waited %d, asked %d", err, waits, asked)
		}
		// Another build holds it: nobody listens, the wait ends with ctx.
		ctx, cancel := context.WithTimeout(t.Context(), time.Minute)
		defer cancel()
		if err := takeSlot(ctx, slots, preempt, waiting); err == nil {
			t.Fatal("took a slot another build holds")
		}
	})
}
