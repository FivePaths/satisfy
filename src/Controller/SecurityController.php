<?php

namespace Playbloom\Controller;

use Playbloom\Security\Oidc\OidcAuthenticator;
use Playbloom\Security\Oidc\OidcProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Controller to handle user login
 */
class SecurityController extends AbstractController
{
    #[Route('/login', name: 'login')]
    public function loginAction(AuthenticationUtils $authenticationUtils, OidcProvider $oidc): Response
    {
        // last username entered by the user
        $username = $authenticationUtils->getLastUsername();
        // get the login error if there is one
        $error = $authenticationUtils->getLastAuthenticationError();
        $provider = $oidc->canSignIn() ? $oidc->label() : null;

        return $this->render('views/login.html.twig', compact('username', 'error', 'provider'));
    }

    /**
     * Sends the person to the OpenID Connect provider, keeping the state,
     * nonce and PKCE verifier OidcAuthenticator checks when they come back.
     */
    #[Route('/login/oidc', name: 'login_oidc', methods: ['GET'])]
    public function oidcStart(Request $request, OidcProvider $oidc): Response
    {
        if (!$oidc->canSignIn()) {
            throw $this->createNotFoundException();
        }
        $pending = [
            'state' => OidcProvider::base64url(random_bytes(32)),
            'nonce' => OidcProvider::base64url(random_bytes(32)),
            'verifier' => OidcProvider::base64url(random_bytes(48)),
        ];
        $request->getSession()->set(OidcAuthenticator::SESSION_KEY, $pending);
        $redirectUri = $this->generateUrl(OidcAuthenticator::CALLBACK_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);

        return new RedirectResponse($oidc->authorizationUrl($redirectUri, $pending['state'], $pending['nonce'], $pending['verifier']));
    }

    /**
     * Answered by OidcAuthenticator; reached only while sign-in through the
     * provider is not configured.
     */
    #[Route('/login/oidc/callback', name: OidcAuthenticator::CALLBACK_ROUTE, methods: ['GET'])]
    public function oidcCallback(): Response
    {
        throw $this->createNotFoundException();
    }
}
