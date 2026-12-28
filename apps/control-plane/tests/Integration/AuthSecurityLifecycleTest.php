<?php
declare(strict_types=1);
namespace ControlPlane\Tests\Integration;
use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Security\ControlUserPrincipal;
final class AuthSecurityLifecycleTest extends DatabaseTestCase
{
    use GeneratesTotp;

    public function testShortExistingPasswordStillAllowsLoginAndAuthenticatedReplacement(): void
    {
        $email = $this->uuid() . '@example.test';
        $id = $this->user($email);
        $old = 'ёжикёж';
        $this->connection->executeStatement('UPDATE commercial.control_users SET password_hash=? WHERE id=?',
            [password_hash($old, PASSWORD_DEFAULT), $id]);
        $security = $this->authSecurityService();
        $auth = $this->authService();
        $session = $security->login($email, $old, '192.0.2.39', 'legacy password', $this->uuid());
        $principal = $auth->authenticateAccessToken($session['access_token']);
        self::assertSame($id, $principal->id());
        $setup = $security->beginTotpSetup($principal, $this->uuid());
        $codes = $security->confirmTotpSetup($principal, $setup['factor_id'], $this->totp($setup['secret'], time()), $this->uuid());
        $security->reauthenticate($principal, $old, null, $codes[0], $this->uuid());
        $principal = $auth->authenticateAccessToken($session['access_token']);
        try {
            $security->changePassword($principal, $old, str_repeat('я', 11), $this->uuid());
            self::fail('An eleven-character replacement was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Password length', $error->getMessage());
        }
        $new = str_repeat('🦔', 12);
        $security->changePassword($principal, $old, $new, $this->uuid());
        self::assertSame('mfa_required', $security->login($email, $new, '192.0.2.39', 'new password', $this->uuid())['status']);
    }

    public function testPasswordSessionCanAcquireRecentMfaWithoutViolatingItsDatabaseContract(): void
    {
        $auth = $this->authService();
        $security = $this->authSecurityService();
        $correlation = $this->uuid();
        $password = 'correct horse battery staple';
        $email = 'reauth-' . bin2hex(random_bytes(5)) . '@example.test';
        $registered = $auth->register($email, '192.0.2.90', $correlation);
        $auth->verifyEmail($registered['verification_token'], $password, $correlation);
        $session = $security->login($email, $password, '192.0.2.90', 'reauth test', $correlation);
        $principal = $auth->authenticateAccessToken($session['access_token']);
        $setup = $security->beginTotpSetup($principal, $correlation);
        $codes = $security->confirmTotpSetup($principal, $setup['factor_id'], $this->totp($setup['secret'], time()), $correlation);

        $security->reauthenticate($principal, $password, null, $codes[0], $correlation);
        $row = $this->connection->fetchAssociative('SELECT authentication_method,mfa_authenticated_at FROM commercial.control_sessions WHERE id=?', [$principal->sessionId()]);
        self::assertIsArray($row);
        self::assertSame('password_recovery', $row['authentication_method']);
        self::assertNotNull($row['mfa_authenticated_at']);
        $security->requireSensitiveMfa($auth->authenticateAccessToken($session['access_token']));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.control_user_recovery_codes WHERE control_user_id=? AND consumed_at IS NOT NULL', [$registered['user_id']]));
        try {
            $security->reauthenticate($principal, $password, null, $codes[0], $correlation);
            self::fail('Consumed recovery code accepted for step-up.');
        } catch (AuthFailure $failure) {
            self::assertSame('mfa_code_invalid', $failure->errorCode);
        }
        $security->reauthenticate($principal, $password, $this->totp($setup['secret'], time() + 30), null, $correlation);
        self::assertSame('password_totp', $this->connection->fetchOne('SELECT authentication_method FROM commercial.control_sessions WHERE id=?', [$principal->sessionId()]));
        $security->requireSensitiveMfa($auth->authenticateAccessToken($session['access_token']));
    }

    public function testMfaChallengeIsSingleUseAndRefreshPreservesEvidence(): void
    {
        $auth=$this->authService(); $security=$this->authSecurityService(); $correlation=$this->uuid();
        $registered=$auth->register('mfa@example.test','192.0.2.2',$correlation); $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
        $secret='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; $factor=$this->uuid(); $cipher=new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (id,control_user_id,secret_ciphertext,key_version,status,confirmed_at) VALUES (?, ?, decode(?, 'hex'),'v1','active',now())",[$factor,$registered['user_id'],bin2hex($cipher->encrypt($secret))]);
        $pending=$security->login('mfa@example.test','correct horse battery staple','192.0.2.2','test',$correlation);
        self::assertSame('mfa_required',$pending['status']); self::assertArrayNotHasKey('access_token',$pending);
        $session=$security->verifyMfaLogin((string)$pending['challenge_token'],$this->totp($secret,time()),null,'192.0.2.2','test',$correlation);
        $row=$this->connection->fetchAssociative("SELECT id,authentication_method,primary_authenticated_at,mfa_authenticated_at FROM commercial.control_sessions WHERE access_token_hash=decode(?,'hex')",[hash('sha256',$session['access_token'])]); self::assertIsArray($row); self::assertSame('password_totp',$row['authentication_method']);
        $before=[$row['id'],$row['authentication_method'],$row['primary_authenticated_at'],$row['mfa_authenticated_at']]; $rotated=$auth->refresh($session['refresh_token'],'192.0.2.2','other',$correlation);
        $after=$this->connection->fetchAssociative('SELECT id,authentication_method,primary_authenticated_at,mfa_authenticated_at FROM commercial.control_sessions WHERE id=?',[$row['id']]); self::assertIsArray($after); self::assertSame($before,[$after['id'],$after['authentication_method'],$after['primary_authenticated_at'],$after['mfa_authenticated_at']]);
        try{$security->verifyMfaLogin((string)$pending['challenge_token'],$this->totp($secret,time()),null,'192.0.2.2','test',$correlation);self::fail('Consumed challenge reused.');}catch(AuthFailure $e){self::assertSame('mfa_challenge_invalid',$e->errorCode);}
        self::assertNotSame($session['refresh_token'],$rotated['refresh_token']);
    }

    public function testInvalidMfaAttemptsPersistAndTerminallyInvalidateChallenge(): void
    {
        $auth=$this->authService();$security=$this->authSecurityService();$correlation=$this->uuid();$email='attempts-'.bin2hex(random_bytes(5)).'@example.test';$registered=$auth->register($email,'192.0.2.5',$correlation);$auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
        $factor=$this->uuid();$cipher=new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');$this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (id,control_user_id,secret_ciphertext,key_version,status,confirmed_at) VALUES (?, ?, decode(?,'hex'),'v1','active',now())",[$factor,$registered['user_id'],bin2hex($cipher->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'))]);
        $pending=$security->login($email,'correct horse battery staple','192.0.2.5','test',$correlation);
        for($i=1;$i<=8;++$i){try{$security->verifyMfaLogin((string)$pending['challenge_token'],'000000',null,'192.0.2.5','test',$correlation);self::fail('Invalid code accepted.');}catch(AuthFailure $e){self::assertSame('mfa_code_invalid',$e->errorCode);}}
        $row=$this->connection->fetchAssociative('SELECT attempts,invalidated_at FROM commercial.control_auth_challenges WHERE token_hash=decode(?,\'hex\')',[hash('sha256',$pending['challenge_token'])]);self::assertIsArray($row);self::assertSame(8,(int)$row['attempts']);self::assertNotNull($row['invalidated_at']);self::assertSame(8,(int)$this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action='control_mfa.login_denied' AND outcome='denied'"));
    }
    public function testPasswordResetUsesHashOnlyArtifactsAndRevokesSessions(): void
    {
        $auth=$this->authService(); $security=$this->authSecurityService(); $id=$this->uuid();
        $registered=$auth->register('reset@example.test','192.0.2.1',$id); $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $id);
        $session=$security->login('reset@example.test','correct horse battery staple','192.0.2.1','test',$id);
        $security->requestPasswordReset('reset@example.test','192.0.2.1',$id);
        $reset=$this->connection->fetchAssociative('SELECT id, encode(token_hash,\'hex\') hash FROM commercial.control_user_password_resets WHERE control_user_id=?',[$registered['user_id']]); self::assertIsArray($reset);
        self::assertNotSame('',(string)$reset['hash']); self::assertSame(0,(int)$this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE payload::text LIKE '%password_reset%' AND payload::text LIKE '%r1.%'"));
        $token=(new \ControlPlane\Identity\Security\TokenCodec('test-only-control-token-secret-at-least-32-chars'))->passwordResetToken((string)$reset['id']);
        try {
            $security->confirmPasswordReset($token, str_repeat('🦔', 11), $id);
            self::fail('A password with fewer than twelve Unicode characters was accepted on reset.');
        } catch (AuthFailure $failure) {
            self::assertSame('password_reset_invalid', $failure->errorCode);
        }
        self::assertNull($this->connection->fetchOne('SELECT consumed_at FROM commercial.control_user_password_resets WHERE id=?', [$reset['id']]));
        $security->confirmPasswordReset($token,'another correct horse battery staple',$id);
        self::assertSame(1,(int)$this->connection->fetchOne('SELECT count(*) FROM commercial.control_sessions WHERE control_user_id=? AND revoked_at IS NOT NULL',[$registered['user_id']]));
        try{$auth->authenticateAccessToken($session['access_token']);self::fail('Revoked session authenticated.');}catch(AuthFailure $e){self::assertSame('invalid_access_token',$e->errorCode);}
    }

    public function testSensitiveMfaPolicyAndSessionMetadataArePerSession(): void
    {
        $security=$this->authSecurityService(); $user=$this->user(); $sessionA=$this->uuid(); $sessionB=$this->uuid();
        foreach([$sessionA,$sessionB] as $session){$this->connection->executeStatement("INSERT INTO commercial.control_sessions (id,control_user_id,access_token_hash,refresh_token_hash,access_expires_at,expires_at,ip_hash,user_agent,authentication_method,mfa_authenticated_at) VALUES (?,?,decode(?,'hex'),decode(?,'hex'),now()+interval '1 hour',now()+interval '1 day',decode(?,'hex'),'test','password_totp',now())",[$session,$user,hash('sha256',$session.'a'),hash('sha256',$session.'r'),hash('sha256',$session)]);}
        $principal=new ControlUserPrincipal($user,'test@example.test','!test-hash!',$sessionA,new \DateTimeImmutable('now'),new \DateTimeImmutable('now'));
        try{$security->requireSensitiveMfa($principal);self::fail('Unenrolled MFA accepted.');}catch(AuthFailure $e){self::assertSame('mfa_enrollment_required',$e->errorCode);}
        $secret='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; $cipher=new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='); $factor=$this->uuid();
        $this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (id,control_user_id,secret_ciphertext,key_version,status,confirmed_at) VALUES (?, ?, decode(?, 'hex'),'v1','active',now())",[$factor,$user,bin2hex($cipher->encrypt($secret))]);
        $security->requireSensitiveMfa($principal);
        $this->connection->executeStatement('UPDATE commercial.control_sessions SET user_agent=NULL WHERE id=?', [$sessionB]);
        $rows=$security->sessions($principal); self::assertCount(2,$rows); self::assertArrayHasKey('mfa_authenticated_at',$rows[0]);
        foreach ($rows as $row) {
            self::assertNull($row['last_used_at'], 'A session may be listed before its first refresh.');
            self::assertSame($row['id'] === $sessionA, $row['current']);
            foreach (['issued_at', 'expires_at', 'primary_authenticated_at', 'mfa_authenticated_at'] as $field) {
                self::assertIsString($row[$field]);
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $row[$field]);
            }
            if ($row['id'] === $sessionB) self::assertNull($row['user_agent']);
        }
    }

    public function testDatabaseAllowsOnlyOneActiveChallengeAndPendingSetup(): void
    {
        $user=$this->user(); $challenge=$this->uuid();
        $this->connection->executeStatement("INSERT INTO commercial.control_auth_challenges (id,control_user_id,token_hash,kind,expires_at) VALUES (?, ?, decode(?,'hex'),'mfa_login',now()+interval '5 minutes')",[$challenge,$user,hash('sha256','first')]);
        $this->expectDatabaseRejection(fn()=>$this->connection->executeStatement("INSERT INTO commercial.control_auth_challenges (id,control_user_id,token_hash,kind,expires_at) VALUES (?, ?, decode(?,'hex'),'mfa_login',now()+interval '5 minutes')",[$this->uuid(),$user,hash('sha256','second')]));
        $cipher=new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (id,control_user_id,secret_ciphertext,key_version,status,expires_at) VALUES (?, ?, decode(?,'hex'),'v1','pending',now()+interval '5 minutes')",[$this->uuid(),$user,bin2hex($cipher->encrypt('JBSWY3DPEHPK3PXP'))]);
        $this->expectDatabaseRejection(fn()=>$this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (id,control_user_id,secret_ciphertext,key_version,status,expires_at) VALUES (?, ?, decode(?,'hex'),'v1','pending',now()+interval '5 minutes')",[$this->uuid(),$user,bin2hex($cipher->encrypt('JBSWY3DPEHPK3PXP'))]));
    }

}
