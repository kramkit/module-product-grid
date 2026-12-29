<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;

/** Keep the original rows and the reviewed values out of client-controlled apply requests. */
class Drafts
{
    private const KEY = 'kramkit_product_grid_drafts';
    private const LIFETIME = 1200;

    /**
     * @param Session $session
     * @param Access $access
     */
    public function __construct(private readonly Session $session, private readonly Access $access)
    {
    }

    /**
     * Keep up to four independent selections in the Admin session.
     *
     * @param array<int,array> $rows
     * @param array $revision
     * @return string
     */
    public function open(array $rows, array $revision = []): string
    {
        $token = bin2hex(random_bytes(32));
        $drafts = $this->active();
        $drafts[$token] = [
            'actor' => $this->access->actor(), 'expires' => time() + self::LIFETIME,
            'rows' => $rows, 'revision' => $revision
        ];
        $this->session->setData(self::KEY, array_slice($drafts, -4, null, true));
        return $token;
    }

    /**
     * Read the original selection for this admin.
     *
     * @param string $token
     * @return array<int,array>
     */
    public function rows(string $token): array
    {
        return $this->get($token)['rows'];
    }

    /**
     * Replace the previous review and bind a fresh token to the exact changes.
     *
     * @param string $token
     * @param array<int,array> $changes
     * @return string
     */
    public function review(string $token, array $changes): string
    {
        $draft = $this->get($token);
        $draft['changes'] = $changes;
        $draft['review'] = bin2hex(random_bytes(32));
        $drafts = $this->active();
        $drafts[$token] = $draft;
        $this->session->setData(self::KEY, $drafts);
        return $draft['review'];
    }

    /**
     * Retire a matching draft after the corresponding operation succeeds.
     *
     * @param string $token
     * @param string $review
     * @return array
     */
    public function consume(string $token, string $review): array
    {
        $draft = $this->get($token);
        if (!isset($draft['review']) || !hash_equals($draft['review'], $review)) {
            throw new LocalizedException(__('Review the current changes before applying them.'));
        }
        $drafts = $this->active();
        unset($drafts[$token]);
        $this->session->setData(self::KEY, $drafts);
        return $draft['changes'];
    }

    /**
     * Return the saved revision bound to this selection.
     *
     * @param string $token
     * @return array
     */
    public function revision(string $token): array
    {
        return $this->get($token)['revision'] ?? [];
    }

    /**
     * Read a matching review without consuming it.
     *
     * @param string $token
     * @param string $review
     * @return array
     */
    public function reviewed(string $token, string $review): array
    {
        $draft = $this->get($token);
        if (!isset($draft['review']) || !hash_equals($draft['review'], $review)) {
            throw new LocalizedException(__('Review the current changes before applying them.'));
        }
        return $draft['changes'];
    }

    /**
     * Check the session owner and expiry before accessing a draft.
     *
     * @param string $token
     * @return array
     */
    private function get(string $token): array
    {
        $draft = $this->active()[$token] ?? null;
        if (!$draft || $draft['actor'] !== $this->access->actor()) {
            throw new LocalizedException(__('This edit session expired. Reopen the selection from Products.'));
        }
        return $draft;
    }

    /**
     * Filter expired selections without extending their lifetime.
     *
     * @return array
     */
    private function active(): array
    {
        return array_filter(
            $this->session->getData(self::KEY) ?? [],
            static fn (array $draft): bool => $draft['expires'] > time()
        );
    }
}
