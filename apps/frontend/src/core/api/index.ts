import {
  getSessionEpoch,
  getSessionPrincipal,
  hasSession,
  runUnauthorizedHandler,
} from '@/core/auth/session';
import { createCommercialAccountApi } from '@/shared/api/commercial/account';
import { createCommercialAnalyticsApi } from '@/shared/api/commercial/analytics';
import { createCommercialAuditApi } from '@/shared/api/commercial/audit';
import {
  commercialSessionHeaders,
  commercialUserContextHeader,
  createCommercialAuthApi,
  isCommercialUnauthorized,
} from '@/shared/api/commercial/auth';
import { createCommercialBillingApi } from '@/shared/api/commercial/billing';
import { createCommercialCatalogApi } from '@/shared/api/commercial/catalog';
import { createCommercialLegalApi } from '@/shared/api/commercial/legal';
import { createPublicAnalyticsApi } from '@/shared/api/commercial/siteAnalytics';
import { createCommercialInvitationApi } from '@/shared/api/commercial/invitations';
import { createCommercialPrivacyApi } from '@/shared/api/commercial/privacy';
import { createCommercialUsageApi } from '@/shared/api/commercial/usage';
import { createHttpClient } from '@/shared/api/http';
import { languageHeaders } from '@/shared/i18n';

// Composition root for the Commercial Control Plane API.
// The transport itself lives in shared/api and is unaware of the session store.
const http = createHttpClient({
  baseUrl: '/api/control',
  browserSession: { headers: commercialSessionHeaders, isActive: hasSession },
  getClientHeaders: (): Record<string, string> => {
    const principal = getSessionPrincipal();
    return principal === null
      ? languageHeaders()
      : { ...languageHeaders(), [commercialUserContextHeader]: principal };
  },
  getSessionEpoch,
  isUnauthorized: isCommercialUnauthorized,
  onUnauthorized: runUnauthorizedHandler,
});

export const commercialAuth = createCommercialAuthApi(http);
export const commercialAccount = createCommercialAccountApi(http);
export const commercialCatalog = createCommercialCatalogApi(http);
export const commercialInvitation = createCommercialInvitationApi(http);
export const commercialBilling = createCommercialBillingApi(http);
export const commercialUsage = createCommercialUsageApi(http);
export const commercialAudit = createCommercialAuditApi(http);
export const commercialAnalytics = createCommercialAnalyticsApi(http);
export const commercialPrivacy = createCommercialPrivacyApi(http);

const publicHttp = createHttpClient({
  baseUrl: '/api/control',
  credentials: 'omit',
  getSessionEpoch,
  onUnauthorized: () => {},
});
export const commercialLegal = createCommercialLegalApi(publicHttp);
export const publicAnalytics = createPublicAnalyticsApi(publicHttp);
