<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{AiConnectionStore, AiPlanQuota, CcusageDaily, CommandCodeAdapter, UiTranslator};
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\{File\UploadedFile, RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class AiUsageController
{
    #[Route('/ai/usage', name:'studio_ai_usage', methods:['GET','POST'])]
    public function page(Request $request, AiConnectionStore $accounts, AiPlanQuota $quota, CcusageDaily $usage,
        CsrfTokenManagerInterface $csrf, UiTranslator $i18n): Response
    {
        $headers = ['Cache-Control'=>'no-store','Referrer-Policy'=>'same-origin'];
        $connections = $accounts->connections();
        $locale = $i18n->locale();
        $tr = static fn (string $de,string $en) => $locale === 'de' ? $de : $en;
        $t = fn (string $key, array $args = []) => $i18n->trans($key, $args);
        $formatDate = fn (int $time) => $i18n->formatDateTime(new \DateTimeImmutable('@'.$time));
        $formatNumber = $i18n->formatNumber(...);
        $scope = 'ai_usage';
        $status = 200;
        $error = null;
        if ($request->isMethod('POST')) {
            $fields = $request->request;
            if (!$csrf->isTokenValid(new CsrfToken($scope, $fields->getString('_token')))) return new Response('',403,$headers);
            $action = $fields->getString('action');
            $id = $fields->getString('provider');
            $model = $fields->getString('model');
            $query = [];
            try {
                if ($action === 'quota') {
                    if ($quota->refresh($id, $fields->getString('generation')) === null) $action = 'quota-token';
                } elseif ($action === 'plan') {
                    $mode = $fields->getString('mode');
                    if (!in_array($mode,['included','metered'],true)) throw new \DomainException('plan');
                    $accounts->setModelPlan($id, $model, $mode === 'included', $fields->getString('revision'),
                        $fields->getString('confirmSubscription') === '1');
                    $query = ['provider'=>$id,'model'=>$model];
                } elseif ($action === 'import') {
                    $file = $request->files->get('report');
                    if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > CcusageDaily::MAX_BYTES) throw new \DomainException('usage_format');
                    $usage->import($fields->getString('source'),$file->getContent());
                } else { return new Response('',400,$headers); }
                return new RedirectResponse('/ai/usage?'.http_build_query(['saved'=>$action]+$query),303,$headers);
            } catch (\DomainException $e) {
                $status = 422;
                $commandCodeError = CommandCodeAdapter::errorMessage($e->getMessage());
                $error = $commandCodeError !== null ? $t($commandCodeError) : match ($e->getMessage()) {
                    'quota_unavailable','nanogpt_response'=>$tr('Der Anbieter hat keinen lesbaren Kontingentstand geliefert.','The provider returned no readable quota.'),
                    'nanogpt_auth'=>$t('NanoGPT hat den Management-Token abgelehnt. Prüfe Gültigkeit und die Berechtigung usage:read.'),
                    'nanogpt_rate_limit'=>$t('NanoGPT hat das Anfragelimit erreicht. Versuche es später erneut.'),
                    'usage_format'=>$tr('Bitte einen ccusage-Tagesbericht für genau eine CLI als JSON hochladen (bis 2 MiB).','Upload a single-source ccusage daily JSON report up to 2 MiB.'),
                    'subscription_confirmation'=>$t('ai.assignment.confirm_subscription_error'),
                    'plan'=>$tr('Bestätige zuerst die Abdeckung des Modells durch deinen Tarif.','Confirm that your plan covers this model.'),
                    default=>$tr('Die Verbindung oder Modellwahl hat sich geändert. Bitte erneut auswählen.','The account or model selection changed. Please select it again.'),
                };
            }
        }
        $token = $csrf->getToken($scope)->getValue();
        $snapshots = [];
        foreach (AiPlanQuota::ENDPOINTS as $id=>$url) {
            if (isset($connections[$id])) $snapshots[$id] = $quota->snapshot($id,$connections[$id]['generation']);
        }
        $days = $usage->recent();
        $languageReturnPath = $request->getRequestUri();
        return StudioView::response('ai-usage', get_defined_vars(), $status, $headers);
    }
}
