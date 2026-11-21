<?php

declare(strict_types=1);

/**
 * Cliente HTTP oficial para Flow.cl (Suscripciones recurrentes PAC + Pagos directos).
 * Firma todas las peticiones con HMAC-SHA256 y valida estrictamente TLS.
 *
 * Variables de entorno:
 *   MYPOSLITE_FLOW_API_KEY
 *   MYPOSLITE_FLOW_SECRET_KEY
 *   MYPOSLITE_FLOW_MODE (sandbox | production)
 */
final class FlowNoConfiguradoException extends RuntimeException
{
}

final class FlowApiException extends RuntimeException
{
}

final class FlowClient
{
    private string $apiKey;
    private string $secretKey;
    private string $baseUrl;
    private string $mode;

    public function __construct(?string $apiKey = null, ?string $secretKey = null, ?string $mode = null)
    {
        $this->apiKey = trim($apiKey ?? (string) (getenv('MYPOSLITE_FLOW_API_KEY') ?: ''));
        $this->secretKey = trim($secretKey ?? (string) (getenv('MYPOSLITE_FLOW_SECRET_KEY') ?: ''));
        $this->mode = strtolower(trim($mode ?? (string) (getenv('MYPOSLITE_FLOW_MODE') ?: 'sandbox')));
        $this->baseUrl = $this->mode === 'production'
            ? 'https://www.flow.cl/api'
            : 'https://sandbox.flow.cl/api';
    }

    public function estaConfigurado(): bool
    {
        return $this->apiKey !== '' && $this->secretKey !== '';
    }

    public function modo(): string
    {
        return $this->mode === 'production' ? 'production' : 'sandbox';
    }

    private function asegurarConfigurado(): void
    {
        if (!$this->estaConfigurado()) {
            throw new FlowNoConfiguradoException('La pasarela de pagos Flow aún no está configurada en este servidor.');
        }
    }

    /** @param array<string, scalar> $params */
    private function firmar(array $params): string
    {
        ksort($params);
        $cadena = '';
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $v = $v ? '1' : '0';
            }
            $cadena .= $k . (string) $v;
        }
        return hash_hmac('sha256', $cadena, $this->secretKey);
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function solicitar(string $method, string $endpoint, array $params = []): array
    {
        $this->asegurarConfigurado();

        $params['apiKey'] = $this->apiKey;
        $params['s'] = $this->firmar($params);

        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $ch = curl_init();
        if ($ch === false) {
            throw new FlowApiException('No se pudo inicializar conexión HTTP con Flow.', 502);
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];

        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($params);
            $opts[CURLOPT_HTTPHEADER] = [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ];
        } else {
            $url .= '?' . http_build_query($params);
            $opts[CURLOPT_HTTPHEADER] = ['Accept: application/json'];
        }

        $opts[CURLOPT_URL] = $url;
        curl_setopt_array($ch, $opts);

        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($resp === false || $err !== '') {
            throw new FlowApiException('No se pudo contactar a Flow: ' . $err, 502);
        }

        $data = json_decode((string) $resp, true);
        if (!is_array($data)) {
            throw new FlowApiException("Respuesta inválida desde Flow (HTTP {$code}).", 502);
        }

        if ($code < 200 || $code >= 300) {
            $msg = is_string($data['message'] ?? null) ? $data['message'] : "HTTP {$code}";
            throw new FlowApiException('Flow rechazó la solicitud: ' . $msg, $code >= 400 && $code < 600 ? $code : 502);
        }

        return $data;
    }

    /** Crea un cliente en Flow para asociar tarjeta y suscripciones recurrentes. */
    public function createCustomer(string $name, string $email, string $externalId): array
    {
        return $this->solicitar('POST', 'customer/create', [
            'name' => mb_substr($name, 0, 100),
            'email' => $email,
            'externalId' => $externalId,
        ]);
    }

    /** Inicia el enrolamiento de tarjeta de crédito/débito (PAC) para cobro automático. */
    public function registerCard(string $customerId, string $urlReturn): array
    {
        return $this->solicitar('POST', 'customer/register', [
            'customerId' => $customerId,
            'url_return' => $urlReturn,
        ]);
    }

    /** Consulta el resultado del enrolamiento de tarjeta mediante el token devuelto por Flow. */
    public function getRegisterStatus(string $token): array
    {
        return $this->solicitar('GET', 'customer/getRegisterStatus', [
            'token' => $token,
        ]);
    }

    /** Obtiene un plan existente en Flow. */
    public function getPlan(string $planId): array
    {
        return $this->solicitar('GET', 'plans/get', [
            'planId' => $planId,
        ]);
    }

    /**
     * Crea un plan de suscripción en Flow.
     * interval: 1=diario, 2=semanal, 3=mensual, 4=anual.
     */
    public function createPlan(
        string $planId,
        string $name,
        int $amountClp,
        int $interval,
        int $intervalCount,
        int $trialPeriodDays,
        string $urlCallback
    ): array {
        return $this->solicitar('POST', 'plans/create', [
            'planId' => $planId,
            'name' => $name,
            'currency' => 'CLP',
            'amount' => $amountClp,
            'interval' => $interval,
            'interval_count' => $intervalCount,
            'trial_period_days' => $trialPeriodDays,
            'days_until_due' => 3,
            'periods_number' => 0,
            'urlCallback' => $urlCallback,
            'charges_retries_number' => 3,
            'currency_convert_option' => 1,
        ]);
    }

    /** Suscribe un cliente con tarjeta enrolada a un plan recurrente en Flow. */
    public function createSubscription(string $planId, string $customerId, ?int $trialPeriodDays = null): array
    {
        $params = [
            'planId' => $planId,
            'customerId' => $customerId,
        ];
        if ($trialPeriodDays !== null && $trialPeriodDays > 0) {
            $params['trial_period_days'] = $trialPeriodDays;
        }
        return $this->solicitar('POST', 'subscription/create', $params);
    }

    /** Obtiene el estado actual de una suscripción recurrente en Flow. */
    public function getSubscription(string $subscriptionId): array
    {
        return $this->solicitar('GET', 'subscription/get', [
            'subscriptionId' => $subscriptionId,
        ]);
    }

    /** Cancela una suscripción en Flow (al final del período actual por defecto). */
    public function cancelSubscription(string $subscriptionId, bool $atPeriodEnd = true): array
    {
        return $this->solicitar('POST', 'subscription/cancel', [
            'subscriptionId' => $subscriptionId,
            'at_period_end' => $atPeriodEnd ? 1 : 0,
        ]);
    }

    /** Crea una orden de pago única (Webpay / Servipag / Mach / Onepay vía Flow). */
    public function createPayment(
        string $commerceOrder,
        string $email,
        int $amountClp,
        string $subject,
        string $urlConfirmation,
        string $urlReturn,
        array $optional = []
    ): array {
        $params = [
            'commerceOrder' => $commerceOrder,
            'subject' => mb_substr($subject, 0, 200),
            'currency' => 'CLP',
            'amount' => $amountClp,
            'email' => $email,
            'urlConfirmation' => $urlConfirmation,
            'urlReturn' => $urlReturn,
        ];
        if ($optional !== []) {
            $params['optional'] = json_encode($optional, JSON_UNESCAPED_UNICODE);
        }
        return $this->solicitar('POST', 'payment/create', $params);
    }

    /** Consulta el estado de una orden de pago única en Flow. */
    public function getPaymentStatus(string $token): array
    {
        return $this->solicitar('GET', 'payment/getStatus', [
            'token' => $token,
        ]);
    }
}
