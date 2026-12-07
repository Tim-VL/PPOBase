<?php declare(strict_types=1);

namespace PPOBase\Service;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\User\UserEntity;

final class AdminUserResolver
{
    public function __construct(
        private readonly EntityRepository $userRepository
    ) {
    }

    /**
     * @return array{id: ?string, name: string}
     */
    public function resolve(Context $context): array
    {
        $source = $context->getSource();
        if (!$source instanceof AdminApiSource || !$source->getUserId()) {
            return ['id' => null, 'name' => 'System'];
        }

        $userId = str_replace('-', '', $source->getUserId());

        try {
            $user = $this->userRepository->search(new Criteria([$userId]), $context)->first();
        } catch (\Throwable) {
            // Attribution must never prevent the business operation from completing.
            return ['id' => $userId, 'name' => $userId];
        }

        if (!$user instanceof UserEntity) {
            return ['id' => $userId, 'name' => $userId];
        }

        $username = trim($user->getUsername());
        $fullName = trim(implode(' ', array_filter([
            $user->getFirstName(),
            $user->getLastName(),
        ])));

        $displayName = match (true) {
            $fullName !== '' && $username !== '' && strcasecmp($fullName, $username) !== 0 => \sprintf('%s (%s)', $fullName, $username),
            $fullName !== '' => $fullName,
            $username !== '' => $username,
            default => $userId,
        };

        return [
            'id' => $userId,
            'name' => mb_substr($displayName, 0, 255),
        ];
    }
}
