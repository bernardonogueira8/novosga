<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Security\Voter;

use App\Entity\Usuario;
use App\Security\UserProvider;
use App\Service\ExtraModulesSettingsService;
use Novosga\Settings\InstalledModule;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * ModuleAccessVoter
 * @extends Voter<string,InstalledModule>
 *
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
final class ModuleAccessVoter extends Voter
{
    private const VIEW = 'view';

    public function __construct(
        private readonly ExtraModulesSettingsService $extraModulesSettings,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::VIEW]) && $subject instanceof InstalledModule;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof Usuario) {
            return false;
        }

        $unidade = $user->getLotacao()?->getUnidade();

        if (
            $this->extraModulesSettings->isExtraModuleKey($subject->key)
            && !$this->extraModulesSettings->isEnabledForUnidade($subject->key, $unidade)
        ) {
            return false;
        }

        if ($this->extraModulesSettings->isNativeModuleReplacedForUnidade($subject->key, $unidade)) {
            return false;
        }

        $roleName = UserProvider::roleName($subject->key);

        return $user->isAdmin() || in_array($roleName, $user->getRoles());
    }
}
