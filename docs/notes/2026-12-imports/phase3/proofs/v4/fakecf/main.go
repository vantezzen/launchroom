// Command fakecf is a stand-in for api.cloudflare.com and the zone's DNS in
// proof V4 (p3h-design §7): it answers the calls of Caddy's cloudflare DNS
// module and serves the TXT records it was given on UDP :53 (with an SOA for
// the test zones, which certmagic needs to find the zone), so Pebble
// validates DNS-01 against them. It makes its own CA and a certificate for
// api.cloudflare.com at start and writes the CA to $CA_OUT. Every request is
// logged (method, path, record name), never the token.
package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/binary"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"log"
	"math/big"
	"net"
	"net/http"
	"os"
	"strings"
	"sync"
	"time"
)

type record struct {
	ID      string `json:"id"`
	Type    string `json:"type"`
	Name    string `json:"name"`
	Content string `json:"content"`
	TTL     int    `json:"ttl"`
}

var (
	mu      sync.Mutex
	records = map[string]record{}
	nextID  = 1
	zone    string
)

func main() {
	go serveDNS()
	ca, leaf := certs()
	if err := os.WriteFile(os.Getenv("CA_OUT"), ca, 0o644); err != nil {
		log.Fatal(err)
	}
	http.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		path := strings.TrimPrefix(r.URL.Path, "/client/v4")
		parts := strings.Split(strings.Trim(path, "/"), "/")
		switch {
		case r.Method == http.MethodGet && path == "/zones":
			name := r.URL.Query().Get("name")
			mu.Lock()
			zone = strings.TrimSuffix(name, ".")
			mu.Unlock()
			log.Printf("GET zones name=%s", name)
			ok(w, []any{map[string]any{"id": "zone1", "name": name, "status": "active"}})
		case len(parts) == 3 && parts[2] == "dns_records" && r.Method == http.MethodGet:
			log.Printf("GET dns_records %s", r.URL.RawQuery)
			mu.Lock()
			out := []record{}
			for _, rec := range records {
				out = append(out, rec)
			}
			mu.Unlock()
			ok(w, out)
		case len(parts) == 3 && parts[2] == "dns_records" && r.Method == http.MethodPost:
			var rec record
			_ = json.NewDecoder(r.Body).Decode(&rec)
			mu.Lock()
			rec.ID = fmt.Sprintf("rec%d", nextID)
			// Cloudflare stores full names; the module may send them relative to the zone.
			if n := strings.TrimSuffix(rec.Name, "."); zone != "" && n != zone && !strings.HasSuffix(n, "."+zone) {
				rec.Name = n + "." + zone
			}
			nextID++
			records[rec.ID] = rec
			mu.Unlock()
			log.Printf("POST dns_records type=%s name=%s", rec.Type, rec.Name)
			ok(w, rec)
		case len(parts) == 4 && parts[2] == "dns_records" && r.Method == http.MethodDelete:
			mu.Lock()
			rec := records[parts[3]]
			delete(records, parts[3])
			mu.Unlock()
			log.Printf("DELETE dns_records name=%s", rec.Name)
			ok(w, map[string]string{"id": parts[3]})
		default:
			log.Printf("%s %s (answered with an empty success)", r.Method, r.URL.Path)
			ok(w, []any{})
		}
	})
	srv := &http.Server{Addr: ":443", TLSConfig: &tls.Config{Certificates: []tls.Certificate{leaf}}, ReadHeaderTimeout: 5 * time.Second}
	log.Fatal(srv.ListenAndServeTLS("", ""))
}

func fqdn(n string) string {
	if strings.HasSuffix(n, ".") {
		return n
	}
	return n + "."
}

func ok(w http.ResponseWriter, result any) {
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(map[string]any{"success": true, "errors": []any{}, "messages": []any{}, "result": result,
		"result_info": map[string]int{"page": 1, "per_page": 100, "count": 1, "total_count": 1, "total_pages": 1}})
}

func certs() ([]byte, tls.Certificate) {
	caKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	caTpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "fakecf CA"},
		NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(24 * time.Hour),
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign}
	caDER, _ := x509.CreateCertificate(rand.Reader, caTpl, caTpl, &caKey.PublicKey, caKey)
	caCert, _ := x509.ParseCertificate(caDER)
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tpl := &x509.Certificate{SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: "api.cloudflare.com"},
		DNSNames: []string{"api.cloudflare.com"}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(24 * time.Hour),
		ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}, KeyUsage: x509.KeyUsageDigitalSignature}
	der, _ := x509.CreateCertificate(rand.Reader, tpl, caCert, &key.PublicKey, caKey)
	return pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: caDER}), tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}
}

// zones answer SOA (certmagic walks up the name until one does).
var zones = map[string]bool{"v4.test.": true, "v4example.test.": true}

// serveDNS answers A (127.0.0.1), SOA for the zones and TXT from the records
// the API was given; everything else is an empty NOERROR.
func serveDNS() {
	pc, err := net.ListenPacket("udp", ":53")
	if err != nil {
		log.Fatal(err)
	}
	ln, err := net.Listen("tcp", ":53")
	if err != nil {
		log.Fatal(err)
	}
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				continue
			}
			go func() {
				defer c.Close()
				_ = c.SetDeadline(time.Now().Add(5 * time.Second))
				for {
					var l [2]byte
					if _, err := io.ReadFull(c, l[:]); err != nil {
						return
					}
					q := make([]byte, binary.BigEndian.Uint16(l[:]))
					if _, err := io.ReadFull(c, q); err != nil {
						return
					}
					resp := answer(q)
					if resp == nil {
						return
					}
					_, _ = c.Write(append([]byte{byte(len(resp) >> 8), byte(len(resp))}, resp...))
				}
			}()
		}
	}()
	buf := make([]byte, 1500)
	for {
		n, addr, err := pc.ReadFrom(buf)
		if err != nil {
			continue
		}
		if resp := answer(buf[:n]); resp != nil {
			_, _ = pc.WriteTo(resp, addr)
		}
	}
}

// answer builds the response to one DNS query (nil: not a query we parse).
func answer(q []byte) []byte {
	n := len(q)
	{
		if n < 12 {
			return nil
		}
		off, name := 12, ""
		for off < n && q[off] != 0 {
			l := int(q[off])
			if off+1+l > n {
				break
			}
			name += strings.ToLower(string(q[off+1:off+1+l])) + "."
			off += 1 + l
		}
		off++
		if off+4 > n {
			return nil
		}
		qtype := binary.BigEndian.Uint16(q[off:])
		question := q[12 : off+4]
		var answers [][]byte
		rr := func(typ uint16, rdata []byte) []byte {
			b := []byte{0xC0, 0x0C, byte(typ >> 8), byte(typ), 0, 1, 0, 0, 0, 0, byte(len(rdata) >> 8), byte(len(rdata))}
			return append(b, rdata...)
		}
		switch qtype {
		case 1:
			answers = append(answers, rr(1, []byte{127, 0, 0, 1}))
		case 6:
			if zones[name] {
				rdata := append(encodeName("ns."+name), encodeName("hostmaster."+name)...)
				rdata = append(rdata, 0, 0, 0, 1, 0, 0, 0x0E, 0x10, 0, 0, 0x02, 0x58, 0, 0x09, 0x3A, 0x80, 0, 0, 0, 0)
				answers = append(answers, rr(6, rdata))
			}
		case 16:
			mu.Lock()
			for _, r := range records {
				if fqdn(strings.ToLower(r.Name)) == name {
					// Cloudflare's API takes TXT content in quotes.
					v := strings.Trim(r.Content, `"`)
					answers = append(answers, rr(16, append([]byte{byte(len(v))}, v...)))
				}
			}
			mu.Unlock()
			log.Printf("DNS TXT %s -> %d answers", name, len(answers))
		}
		resp := []byte{q[0], q[1], 0x84, 0x00, 0, 1, 0, byte(len(answers)), 0, 0, 0, 0}
		resp = append(resp, question...)
		for _, a := range answers {
			resp = append(resp, a...)
		}
		return resp
	}
}

func encodeName(n string) []byte {
	var b []byte
	for _, l := range strings.Split(strings.TrimSuffix(n, "."), ".") {
		b = append(b, byte(len(l)))
		b = append(b, l...)
	}
	return append(b, 0)
}
