package main

import (
	laravel "go.laravel.com"

	"guestbook/bootstrap"
)

func main() {
	laravel.Run(bootstrap.Options())
}
