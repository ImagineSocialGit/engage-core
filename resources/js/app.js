import Alpine from 'alpinejs'

import initializeBillingInvoiceDesign from './pages/billing-invoice-design'
import billingLineItemEditor from './pages/billing-line-item-editor'
import flowRouteEditor from './pages/flow-route-editor'
import initializeMediaLibrary from './pages/media-library'
import initializeSchedulingPublicBooking from './pages/scheduling-public-booking'
import webinarRegistrationPage from './pages/webinar-registration'
import initializePublicHumanVerification from './public-human-verification'
import { createReportingClient } from './reporting/client'

window.Alpine = Alpine
window.EngageReporting = createReportingClient()

Alpine.data('billingLineItemEditor', billingLineItemEditor)
Alpine.data('flowRouteEditor', flowRouteEditor)
Alpine.data('webinarRegistrationPage', webinarRegistrationPage)

Alpine.start()

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeBillingInvoiceDesign)
    document.addEventListener('DOMContentLoaded', initializeSchedulingPublicBooking)
    document.addEventListener('DOMContentLoaded', initializeMediaLibrary)
    document.addEventListener('DOMContentLoaded', initializePublicHumanVerification)
} else {
    initializeBillingInvoiceDesign()
    initializeSchedulingPublicBooking()
    initializeMediaLibrary()
    initializePublicHumanVerification()
}