package bootstrap

import (
	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/db/postgres"
)

func Options() laravel.Options {
	return laravel.Options{
		Routes:  laravel.Routes{Health: "/up"},
		Drivers: []db.Driver{postgres.Driver},
	}
}
