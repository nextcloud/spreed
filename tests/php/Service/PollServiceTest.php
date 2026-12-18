<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Tests\php\Service;

use OCA\Talk\Model\Attendee;
use OCA\Talk\Model\Poll;
use OCA\Talk\Model\PollMapper;
use OCA\Talk\Model\Vote;
use OCA\Talk\Model\VoteMapper;
use OCA\Talk\Participant;
use OCA\Talk\Room;
use OCA\Talk\Service\PollService;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PollServiceTest extends TestCase {
	public static function visibilityFlagModes(): array {
		return array_map(static fn (int $mode): array => [$mode], range(0, 15));
	}

	#[DataProvider('visibilityFlagModes')]
	public function testBroadcastRespectsVisibilityFlags(int $mode): void {
		$poll = $this->createPoll(Poll::STATUS_OPEN, $mode);
		$anonymous = ($mode & Poll::MODE_HIDDEN) !== 0;
		$names = !$anonymous && ($mode & Poll::MODE_SHOW_NAMES_BEFORE_VOTING) !== 0;
		$results = $names || ($mode & Poll::MODE_SHOW_RESULTS_BEFORE_VOTING) !== 0;
		$vote = $this->createVote('alice', 0);
		$this->voteMapper->expects($names ? $this->once() : $this->never())->method('findByPollId')->willReturn([$vote]);
		$this->voteMapper->expects($this->never())->method('findByPollIdForActor');

		$data = $this->service->renderPoll($poll);
		$this->assertSame($results ? ['option-0' => 2, 'option-1' => 1] : [], $data['votes']);
		$this->assertSame($results ? 3 : 0, $data['numVoters']);
		$this->assertSame($names, isset($data['details']));
		$this->assertArrayNotHasKey('votedSelf', $data);
	}

	protected IDBConnection&MockObject $connection;
	protected PollMapper&MockObject $pollMapper;
	protected VoteMapper&MockObject $voteMapper;
	protected PollService $service;

	public function setUp(): void {
		parent::setUp();
		$this->connection = $this->createMock(IDBConnection::class);
		$this->pollMapper = $this->createMock(PollMapper::class);
		$this->voteMapper = $this->createMock(VoteMapper::class);
		$this->service = new PollService(
			$this->connection,
			$this->pollMapper,
			$this->voteMapper,
		);
	}

	protected function createPoll(int $status, int $resultMode, int $numVoters = 3): Poll {
		$poll = new Poll();
		$poll->setId(42);
		$poll->setRoomId(1);
		$poll->setQuestion('Question?');
		$poll->setOptions(['A', 'B']);
		$poll->setVotes(json_encode($numVoters === 0 ? [] : [0 => 2, 1 => 1]));
		$poll->setNumVoters($numVoters);
		$poll->setActorType(Attendee::ACTOR_USERS);
		$poll->setActorId('author');
		$poll->setDisplayName('Author');
		$poll->setStatus($status);
		$poll->setResultMode($resultMode);
		$poll->setMaxVotes(0);
		return $poll;
	}

	protected function createVote(string $actorId, int $optionId): Vote {
		$vote = new Vote();
		$vote->setPollId(42);
		$vote->setRoomId(1);
		$vote->setActorType(Attendee::ACTOR_USERS);
		$vote->setActorId($actorId);
		$vote->setDisplayName($actorId);
		$vote->setOptionId($optionId);
		return $vote;
	}

	protected function createParticipant(string $actorId, int $participantType): Participant {
		$attendee = Attendee::fromRow([
			'actor_type' => Attendee::ACTOR_USERS,
			'actor_id' => $actorId,
			'participant_type' => $participantType,
		]);
		return new Participant($this->createMock(Room::class), $attendee, null);
	}

	public static function dataRenderPoll(): array {
		$counts = ['option-0' => 2, 'option-1' => 1];
		$details = [
			['actorType' => 'users', 'actorId' => 'voter', 'actorDisplayName' => 'voter', 'optionId' => 0],
			['actorType' => 'users', 'actorId' => 'other', 'actorDisplayName' => 'other', 'optionId' => 1],
		];
		$open = Poll::STATUS_OPEN;
		$closed = Poll::STATUS_CLOSED;
		$public = Poll::MODE_PUBLIC;
		$hidden = Poll::MODE_HIDDEN;
		$user = Participant::USER;
		$mod = Participant::MODERATOR;

		// status, mode, viewer [actorId, type] or null, voted self, expected votes, numVoters, details, votedSelf (null = key absent)
		return [
			// Open public poll
			'open public, room-wide' => [$open, $public, null, false, [], 0, null, null],
			'open public, non-voter' => [$open, $public, ['user', $user], false, [], 0, null, []],
			'open public, voter' => [$open, $public, ['voter', $user], true, $counts, 3, null, [0]],
			'open public, moderator not voted' => [$open, $public, ['mod', $mod], false, [], 3, null, []],
			'open public, author not voted' => [$open, $public, ['author', $user], false, [], 3, null, []],
			// Open hidden poll: results are never shown before closing
			'open hidden, room-wide' => [$open, $hidden, null, false, [], 0, null, null],
			'open hidden, voter' => [$open, $hidden, ['voter', $user], true, [], 0, null, [0]],
			'open hidden, moderator' => [$open, $hidden, ['mod', $mod], false, [], 3, null, []],
			// Closed public poll: results and details for everyone
			'closed public, room-wide' => [$closed, $public, null, false, $counts, 3, $details, null],
			'closed public, non-voter' => [$closed, $public, ['user', $user], false, $counts, 3, $details, []],
			'closed public, voter' => [$closed, $public, ['voter', $user], true, $counts, 3, $details, [0]],
			// Closed hidden poll: results but no details
			'closed hidden, room-wide' => [$closed, $hidden, null, false, $counts, 3, null, null],
			'closed hidden, voter' => [$closed, $hidden, ['voter', $user], true, $counts, 3, null, [0]],
		];
	}

	#[DataProvider('dataRenderPoll')]
	public function testRenderPoll(int $status, int $resultMode, ?array $viewer, bool $votedSelf, array $expectedVotes, int $expectedNumVoters, ?array $expectedDetails, ?array $expectedVotedSelf): void {
		$poll = $this->createPoll($status, $resultMode);
		$participant = $viewer === null ? null : $this->createParticipant($viewer[0], $viewer[1]);
		$ownVotes = $votedSelf ? [$this->createVote($viewer[0], 0)] : [];

		$this->voteMapper->method('findByPollIdForActor')
			->willReturn($ownVotes);
		$this->voteMapper->method('findByPollId')
			->willReturn([$this->createVote('voter', 0), $this->createVote('other', 1)]);

		$data = $this->service->renderPoll($poll, $participant);

		$this->assertSame($expectedVotes, $data['votes']);
		$this->assertSame($expectedNumVoters, $data['numVoters']);
		if ($expectedDetails === null) {
			$this->assertArrayNotHasKey('details', $data);
		} else {
			$this->assertSame($expectedDetails, $data['details']);
		}
		if ($expectedVotedSelf === null) {
			$this->assertArrayNotHasKey('votedSelf', $data);
		} else {
			$this->assertSame($expectedVotedSelf, $data['votedSelf']);
		}
		$this->assertSame('Question?', $data['question']);
		$this->assertSame(['A', 'B'], $data['options']);
	}

	public static function dataRenderDraftPoll(): array {
		return [
			'room-wide' => [null, null],
			'moderator' => [['mod', Participant::MODERATOR], []],
			'author' => [['author', Participant::USER], []],
		];
	}

	#[DataProvider('dataRenderDraftPoll')]
	public function testRenderDraftPoll(?array $viewer, ?array $expectedVotedSelf): void {
		$poll = $this->createPoll(Poll::STATUS_DRAFT, Poll::MODE_PUBLIC, 0);
		$participant = $viewer === null ? null : $this->createParticipant($viewer[0], $viewer[1]);
		$this->voteMapper->method('findByPollIdForActor')
			->willReturn([]);
		$this->voteMapper->expects($this->never())
			->method('findByPollId');

		$data = $this->service->renderPoll($poll, $participant);

		$this->assertSame(Poll::STATUS_DRAFT, $data['status']);
		$this->assertSame([], $data['votes']);
		$this->assertSame(0, $data['numVoters']);
		$this->assertArrayNotHasKey('details', $data);
		if ($expectedVotedSelf === null) {
			$this->assertArrayNotHasKey('votedSelf', $data);
		} else {
			$this->assertSame($expectedVotedSelf, $data['votedSelf']);
		}
	}

	public function testRenderPollAfterVoteWasWithdrawn(): void {
		$poll = $this->createPoll(Poll::STATUS_OPEN, Poll::MODE_PUBLIC);
		$participant = $this->createParticipant('voter', Participant::USER);

		$this->voteMapper->expects($this->never())
			->method('findByPollIdForActor');

		$data = $this->service->renderPoll($poll, $participant, []);
		$this->assertSame([], $data['votes']);
		$this->assertSame(0, $data['numVoters']);
		$this->assertSame([], $data['votedSelf']);
	}

	public function testRenderPollUsesProvidedVotedSelf(): void {
		$poll = $this->createPoll(Poll::STATUS_OPEN, Poll::MODE_PUBLIC);
		$participant = $this->createParticipant('voter', Participant::USER);

		$this->voteMapper->expects($this->never())
			->method('findByPollIdForActor');

		$data = $this->service->renderPoll($poll, $participant, [$this->createVote('voter', 1)]);
		$this->assertSame(['option-0' => 2, 'option-1' => 1], $data['votes']);
		$this->assertSame([1], $data['votedSelf']);
	}

	public static function dataRoomWideView(): array {
		return [
			// Sent by the signaling listener when a poll was closed
			'closed public poll' => [Poll::STATUS_CLOSED, Poll::MODE_PUBLIC, 3],
			'closed hidden poll' => [Poll::STATUS_CLOSED, Poll::MODE_HIDDEN, 3],
		];
	}

	#[DataProvider('dataRoomWideView')]
	public function testRoomWideViewPollSummary(int $status, int $resultMode, int $numVoters): void {
		$poll = $this->createPoll($status, $resultMode, $numVoters);
		$this->voteMapper->method('findByPollId')
			->willReturn($numVoters === 0 ? [] : [$this->createVote('voter', 0), $this->createVote('other', 1)]);
		$this->voteMapper->method('findByPollIdForActor')
			->willReturnCallback(fn (int $pollId, string $actorType, string $actorId): array
				=> $actorId === 'voter' && $numVoters !== 0 ? [$this->createVote('voter', 0)] : []);

		$roomWide = $this->service->renderPoll($poll);
		$this->assertArrayNotHasKey('votedSelf', $roomWide);

		foreach ([['user', Participant::USER], ['voter', Participant::USER], ['mod', Participant::MODERATOR], ['author', Participant::USER]] as [$actorId, $type]) {
			$view = $this->service->renderPoll($poll, $this->createParticipant($actorId, $type));
			unset($view['votedSelf']);
			$this->assertSame($roomWide, $view, 'View of ' . $actorId);
		}
	}

	public function testRoomWideViewPollNotVoted(): void {
		$poll = $this->createPoll(Poll::STATUS_OPEN, Poll::MODE_PUBLIC);

		$data = $this->service->renderPoll($poll);

		$this->assertSame([], $data['votes']);
		$this->assertSame(0, $data['numVoters']);
		$this->assertArrayNotHasKey('details', $data);
		$this->assertArrayNotHasKey('votedSelf', $data);
	}
}
