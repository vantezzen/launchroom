package api

import (
	"context"
	"net/http"
)

// OpenDatabaseAccessRequest is the body of POST …/database-accesses.
type OpenDatabaseAccessRequest struct {
	AllowWrites     bool `json:"allowWrites"`
	DurationMinutes int  `json:"durationMinutes"`
}

// DatabaseAccess is components.schemas.DatabaseAccessResource.
type DatabaseAccess struct {
	ID             string   `json:"id"`
	Status         string   `json:"status"`
	Engine         *string  `json:"engine"`
	Addresses      []string `json:"addresses"`
	Port           *int     `json:"port"`
	Database       *string  `json:"database"`
	Username       string   `json:"username"`
	Password       *string  `json:"password"`
	CertificatePEM *string  `json:"certificatePem"`
	AllowWrites    bool     `json:"allowWrites"`
	AllowFrom      []string `json:"allowFrom"`
	ExpiresAt      string   `json:"expiresAt"`
	EndReason      *string  `json:"endReason"`
	// ConnectionsPerMinute is what the server takes from one address; 0 from
	// a dashboard that doesn't say (20 then).
	ConnectionsPerMinute int `json:"connectionsPerMinute"`
	// ConnectionLimit is how many it takes at once; 0 from a dashboard that
	// doesn't say.
	ConnectionLimit int `json:"connectionLimit"`
}

// OpenDatabase is POST …/database-accesses. It is never sent twice: the
// first one may have opened a port.
func (c *Client) OpenDatabase(ctx context.Context, envID, serviceID string, body OpenDatabaseAccessRequest) (DatabaseAccess, error) {
	var a DatabaseAccess
	return a, c.do(ctx, request{method: http.MethodPost, path: servicePath(envID, serviceID, "/database-accesses"), body: body}, &a, nil)
}

// DatabaseAccess is GET /database-accesses/{id}.
func (c *Client) DatabaseAccess(ctx context.Context, id string) (DatabaseAccess, error) {
	var a DatabaseAccess
	return a, get(ctx, c, "/database-accesses/"+seg(id), nil, &a, nil)
}

// EndDatabaseAccess is DELETE /database-accesses/{id}.
func (c *Client) EndDatabaseAccess(ctx context.Context, id string) error {
	return c.do(ctx, request{method: http.MethodDelete, path: "/database-accesses/" + seg(id)}, nil, nil)
}
