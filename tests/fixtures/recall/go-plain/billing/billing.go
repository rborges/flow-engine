package billing

type Ledger struct{}

func Audit() {
}

func Charge() {
	Audit()
	ledger := &Ledger{}
	ledger.Record()
}

func (l *Ledger) Record() {
	Audit()
}
