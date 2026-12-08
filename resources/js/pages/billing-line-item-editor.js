const MAX_LINES = 50
const MAX_DESCRIPTION = 500
const TOKEN = /\{\{([a-z][a-z0-9_]{0,31})\}\}/g

export default function billingLineItemEditor(initialLines, saved) {
    return {
        lines: [],
        saved,
        selection: '',
        values: [],
        error: '',
        nextId: 0,

        init() {
            this.lines = initialLines.map(line => this.makeLine(line))
            if (!this.lines.length) this.lines.push(this.makeLine())
        },

        makeLine({ description = '', amount = '' } = {}) {
            return { description, amount, id: this.nextId++, copies: '1' }
        },

        get selected() {
            return this.selection === '' ? null : this.saved[this.selection] ?? null
        },

        get emptyPlaceholder() {
            return this.lines.length === 1 && this.lines[0].description.trim() === '' && this.lines[0].amount.trim() === ''
        },

        get remaining() {
            return MAX_LINES - this.lines.length + (this.emptyPlaceholder ? 1 : 0)
        },

        choose(index) {
            this.selection = index
            this.values = (this.selected?.variables ?? []).map(() => '')
            this.error = ''
        },

        variableLabel(variable) {
            const label = variable.replaceAll('_', ' ')
            return label.charAt(0).toUpperCase() + label.slice(1)
        },

        addSaved() {
            this.error = ''
            const service = this.selected
            if (!service) return

            const variables = service.variables
            const values = variables.map((_, index) => String(this.values[index] ?? '').trim())
            let substitutions = [values]
            if (variables.length === 1) {
                substitutions = values[0].split(/\r\n|\n|\r/).map(value => value.trim()).filter(Boolean).map(value => [value])
            }
            if (!substitutions.length || substitutions.some(row => row.some(value => !value))) {
                this.error = 'Enter a value for every variable.'
                return
            }
            if (substitutions.length > this.remaining) {
                this.error = `Only ${this.remaining} more service lines can be added. No lines were added.`
                return
            }

            const rows = substitutions.map(row => ({
                description: variables.length === 0 ? service.description : service.description.replace(TOKEN, (_, variable) => row[variables.indexOf(variable)]),
                amount: service.amount,
            }))
            if (rows.some(row => !row.description.trim() || Array.from(row.description).length > MAX_DESCRIPTION)) {
                this.error = `Each resulting description must be between 1 and ${MAX_DESCRIPTION} characters. No lines were added.`
                return
            }

            if (this.emptyPlaceholder) this.lines.splice(0, 1)
            this.lines.push(...rows.map(row => this.makeLine(row)))
            this.values = variables.map(() => '')
        },

        addBlank() {
            this.error = ''
            if (this.lines.length < MAX_LINES) this.lines.push(this.makeLine())
        },

        duplicate(index) {
            this.error = ''
            const line = this.lines[index]
            if (!line) return
            const input = String(line.copies).trim()
            const count = Number(input)
            if (!/^[1-9][0-9]?$/.test(input) || count > MAX_LINES - this.lines.length) {
                this.error = `Enter a whole number of additional copies from 1 to ${MAX_LINES - this.lines.length}. No lines were added.`
                return
            }
            this.lines.splice(index + 1, 0, ...Array.from({ length: count }, () => this.makeLine(line)))
            line.copies = '1'
        },

        remove(index) {
            if (this.lines.length > 1) this.lines.splice(index, 1)
            this.error = ''
        },

        cents(value) {
            if (!/^[0-9]{1,7}(\.[0-9]{1,2})?$/.test(value)) return 0
            const [whole, fraction = ''] = value.split('.')
            return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
        },

        total() {
            return (this.lines.reduce((sum, line) => sum + this.cents(line.amount), 0) / 100).toLocaleString('en-US', { style: 'currency', currency: 'USD' })
        },
    }
}